<?php

namespace App\Domain\Generation\Stages;

use App\Domain\Expert\AgentPool;
use App\Domain\Expert\ExpertTeam;
use App\Domain\Expert\KnowledgePack;
use App\Domain\Expert\SessionContextBridge;
use App\Domain\Generation\Artifacts\ApprovalFlowBuilder;
use App\Domain\Generation\Artifacts\DataFlowBuilder;
use App\Domain\Generation\Artifacts\DataFlowCatalog;
use App\Domain\Generation\Artifacts\Dashboard\DashboardDesigner;
use App\Domain\Generation\Artifacts\PageBuilder;
use App\Domain\Generation\Artifacts\PatternCatalog;
use App\Domain\Generation\Artifacts\PrintTemplateBuilder;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Domain\Generation\Contract\StageContracts;
use App\Domain\Generation\Contract\ValidationIssue;
use App\Domain\Generation\Contract\ValidationResult;
use App\Domain\Generation\Exceptions\BlueprintValidationException;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\Followthrough\StepDefaults;
use App\Domain\Generation\GenerationFailedException;
use App\Domain\Generation\GenerationRunner;
use App\Domain\Generation\Pipeline\PipelineProgress;
use App\Domain\Generation\Prompt\PromptLibrary;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Turn\TurnContext;
use App\Models\AiGenBlueprint;
use App\Models\AiGenSession;
use App\Models\AiPattern;

/**
 * 阶段 6：审批流与打印模板。
 *
 * 模型只做选型和填参（哪张表单走哪种审批、按哪个字段分级、打印表头放哪几个字段），
 * 真正的审批流图和打印网格由 ApprovalFlowBuilder / PrintTemplateBuilder 展开。
 *
 * 这么分工的原因很实际：审批流的兜底分支、打印模板的合并子格占位和子表锚点，
 * 都是「漏了不报错、导进去才炸」的细节。让代码负责这些，模型负责业务判断。
 */
class ArtifactsService
{
    /**
     * 一批最多问多少张表单。
     *
     * 定在 8 是按输出长度倒推的：一张表单的选型加参数约 200 token，8 张连同
     * 打印模板的列清单约 3k，离 8192 的输出预算还有富余。再多就要赌模型
     * 不被截断，而截断的代价是最后几张表的审批流无声无息地消失。
     */
    private const MAX_FORMS_PER_BATCH = 8;

    /**
     * 一套系统最多生成多少条数据流。
     *
     * 不是技术上限，是「一屏看得完」的上限。数据工厂的卡片数还受套餐额度约束，
     * 真正的截断在导入时按 priority 从后往前发生；这里只是不让一份庞大的知识包
     * 一口气铺出三十张没人看的报表。
     *
     * 跟着表单数走（product/45 S5）：每 3 张表单一条，最少 10 条、最多 20 条。
     * 一套 45 张表单的安全生产系统约 15 条，15 张的精简版仍是 10 条。
     */
    public const MAX_DATA_FLOWS = 20;

    public const MIN_DATA_FLOWS = 10;

    /** 这套系统最多铺几条数据流 */
    public static function dataFlowLimit(int $forms): int
    {
        return min(self::MAX_DATA_FLOWS, max(self::MIN_DATA_FLOWS, intdiv(max(0, $forms), 3)));
    }

    /** 过程提示里说专家在做什么 */
    private const AGENT_SCOPE = '审批与打印';

    public function __construct(
        private readonly GenerationRunner $runner,
        private readonly SessionService $sessions,
        private readonly BlueprintRepository $blueprints,
        private readonly PromptLibrary $prompts,
        private readonly PatternCatalog $patterns,
        private readonly DataFlowCatalog $dataFlows,
        // W1：驾驶舱 / 看板交给模型设计（一次调用，失败保留 PageBuilder 的规则底稿）
        private readonly ?DashboardDesigner $dashboardDesigner = null,
    ) {}

    /**
     * @throws GenerationFailedException
     * @throws StageConflictException
     */
    public function generate(AiGenSession $session): AiGenBlueprint
    {
        $this->sessions->assertStageReady($session, Stage::Artifacts);

        $current = $this->blueprints->latest($session);

        if ($current->formColumns() === []) {
            throw StageConflictException::nothingToGenerate(Stage::Artifacts);
        }

        $batches = $this->batches($current, ExpertTeam::hasMembers($session));

        if (count($batches) > 1) {
            return $this->generateInBatches($session, $current, $batches);
        }

        $catalog = $this->catalogFor($session);
        $flowCatalog = $this->dataFlowCatalogFor($session);

        $prompt = $this->prompts->build(Stage::Artifacts, [
            'session' => $session,
            'app_name' => $current->appName(),
            'approval_menu' => $catalog->menuFor(AiPattern::KIND_APPROVAL_FLOW),
            'print_menu' => $catalog->menuFor(AiPattern::KIND_PRINT_TEMPLATE),
            'data_flow_menu' => $flowCatalog->menu(),
            'flow_forms_text' => $this->formsText($current, true),
            'forms_text' => $this->formsText($current, false),
            'answers_text' => $this->answersText($current),
            'hints_text' => $this->hintsText($session->knowledgePack(), $current->formColumns()),
            'named_approvals_text' => \App\Domain\Generation\Followthrough\NamedApprovals::promptText(\App\Domain\Generation\Followthrough\SaidParse::intent((string) $session->intent_text, $current)),
        ]);

        $session = $this->sessions->beginGeneration($session, Stage::Artifacts);
        // 表单少、一次问完：谁的表单在这一批里，就是谁在做
        $working = $this->ownersOf($session, $current->formColumns());

        foreach ($working as $expertId) {
            ExpertTeam::announce($session, $expertId, self::AGENT_SCOPE);
        }

        try {
            $outcome = $this->runner->run(
                $session,
                Stage::Artifacts,
                $prompt['system'],
                SessionContextBridge::withMemory($session, $prompt['user']),
                fn (array $json): array => $this->interpret($current, $json, $catalog, $flowCatalog, $session->knowledgePack(), true, \App\Domain\Generation\Followthrough\SaidParse::intent((string) $session->intent_text, $current)),
                $prompt['options'],
            );
        } catch (GenerationFailedException $e) {
            $this->sessions->failGeneration($session, $e->getMessage());

            throw $e;
        } finally {
            foreach ($working as $expertId) {
                ExpertTeam::announce($session, $expertId, self::AGENT_SCOPE, 'done');
            }
        }

        $blueprint = $current->withMerge($outcome['value']);
        // 复测 F11 · 阻塞②：客户点名的审批角色 / 金额档位，第一次展开后照原话补进审批流
        $blueprint = $this->namedApprovals($session, $current, $blueprint, $catalog);
        $blueprint = $this->mentionApprovals($session, $blueprint, $catalog); // E4：@ 了谁审批 / 抄送给谁，照原话设上
        $blueprint = self::approverFields($blueprint);
        $blueprint = self::stepDefaults($current, $blueprint);
        $blueprint = $this->dashboardDesigner?->design($session, $blueprint) ?? $blueprint;
        $this->announceItems($session, $outcome['value']);

        return $this->sessions->completeGeneration($session, Stage::Artifacts, $blueprint, $session->user_id);
    }

    /**
     * 每条审批流、每份打印模板都单独报一声「好了」。
     *
     * 展开是代码做的，一瞬间全出来；但对用户来说它们是一件件产物，前端按这些事件
     * 逐个在目录树上打勾、放揭示动画，比「审批流与打印模板配置完成」一句话实在。
     *
     * @param  array<string, mixed>  $value  interpret 之后的产物
     */
    private function announceItems(AiGenSession $session, array $value): void
    {
        $turn = TurnContext::current();

        foreach (['approval_flows' => 'flow', 'print_templates' => 'print', 'data_flows' => 'report'] as $section => $kind) {
            foreach (is_array($value[$section] ?? null) ? $value[$section] : [] as $item) {
                $key = (string) ($item['__columnKey'] ?? '');

                if ($key === '') {
                    continue;
                }

                $name = $kind === 'flow'
                    ? (string) ($item['form_name'] ?? $key)
                    : (string) ($item['name'] ?? $item['form_name'] ?? $key);

                PipelineProgress::itemDone($session, Stage::Artifacts, $key, $name, true, ['kind' => $kind]);
                $turn?->itemDone(Stage::Artifacts, $key, ['name' => $name, 'ok' => true, 'kind' => $kind]);
            }
        }
    }

    /**
     * 表单多到一次问不完时，按模块分批并发问，再把选型合并起来统一展开。
     *
     * 一套安全生产管理有二十多张作业票，把它们的字段清单一次塞进提示词，输出
     * 必然撞上 max_tokens —— 而被截断的 JSON 里，最后那几张表的审批流就这么
     * 无声无息地没了。分批之后每批只看几张表，反而选得更准。
     *
     * 展开仍然只做一次：覆盖度检查（哪张流程表单没配审批）要看到全部表单才算得对。
     *
     * @param  array<int, array<int, array>>  $batches
     *
     * @throws GenerationFailedException
     */
    private function generateInBatches(AiGenSession $session, Blueprint $current, array $batches): AiGenBlueprint
    {
        $pack = $session->knowledgePack();
        $catalog = $this->catalogFor($session);
        $flowCatalog = $this->dataFlowCatalogFor($session);
        $answers = $this->answersText($current);
        $total = count($batches);

        $session = $this->sessions->beginGeneration($session, Stage::Artifacts);

        // 每批一回来就记一格进度：产物这一格最慢的就是等模型，让进度条动起来
        PipelineProgress::setTotal($session, Stage::Artifacts, $total);
        $turn = TurnContext::current();
        $labels = [];

        for ($i = 0; $i < $total; $i++) {
            $labels['b'.$i] = sprintf('第 %d/%d 批审批与打印选型', $i + 1, $total);
        }

        $team = ExpertTeam::hasMembers($session);
        $items = [];

        foreach ($batches as $index => $columns) {
            // 多专家时一批只属于一位专家，见 batches()
            $items['b'.$index] = [
                'expert_id' => $this->ownersOf($session, $columns)[0] ?? null,
                'scope' => $total > 1 ? self::AGENT_SCOPE.'（第 '.($index + 1).' 批）' : self::AGENT_SCOPE,
            ];
        }

        $pool = null;

        $onItem = function (string $key, mixed $outcome) use ($session, $labels, $turn, &$pool): void {
            $pool?->settled($key);
            $ok = ! $outcome instanceof GenerationFailedException;
            PipelineProgress::itemDone($session, Stage::Artifacts, $key, $labels[$key] ?? $key, $ok, ['kind' => 'batch']);
            $turn?->status('artifacts_'.$key, ($labels[$key] ?? $key).($ok ? '完成' : '失败'), 'done');
        };

        try {
            $requests = [];

            foreach ($batches as $index => $columns) {
                $keys = array_map(static fn (array $c): string => (string) ($c['key'] ?? ''), $columns);

                $prompt = $this->prompts->build(Stage::Artifacts, [
                    'session' => $session,
                    'app_name' => $current->appName(),
                    'approval_menu' => $catalog->menuFor(AiPattern::KIND_APPROVAL_FLOW),
                    'print_menu' => $catalog->menuFor(AiPattern::KIND_PRINT_TEMPLATE),
                    'flow_forms_text' => $this->formsTextFor($current, $columns, true),
                    'forms_text' => $this->formsTextFor($current, $columns, false),
                    'answers_text' => $answers,
                    'hints_text' => $this->hintsText($pack, $columns),
                    'named_approvals_text' => \App\Domain\Generation\Followthrough\NamedApprovals::promptText(\App\Domain\Generation\Followthrough\SaidParse::intent((string) $session->intent_text, $current)),
                    // 数据流是整套系统一盘棋的事（一条隐患闭环率横跨所有部门），
                    // 分批问会让每一批各出一份，合并起来全是重复。分批时由知识包直接铺
                    'data_flow_menu' => '',
                    'batch_text' => sprintf(
                        '这是第 %d/%d 批。你只负责下面列出的这几张表单，别的表单由其他批次处理，'
                        .'不要为它们输出任何内容。',
                        $index + 1,
                        $total,
                    ).($team ? $this->expertNote($session, $items['b'.$index]['expert_id']) : ''),
                ]);

                $requests['b'.$index] = [
                    'system' => $prompt['system'],
                    'user' => SessionContextBridge::withMemory($session, $prompt['user']),
                    'options' => $prompt['options'],
                    'keys' => array_flip($keys),
                ];
            }

            $pool = AgentPool::start($session, $items);
            $batch = $this->runner->runBatch(
                $session,
                Stage::Artifacts,
                $requests,
                fn (string $key, array $json): array => $this->interpretBatch($json, $requests[$key]['keys'], $catalog),
                ['on_item' => $onItem, 'labels' => $labels],
            );
        } catch (StageConflictException $e) {
            $this->sessions->failGeneration($session, $e->getMessage());

            throw $e;
        } finally {
            $pool?->finish();
        }

        $specs = ['approval_flows' => [], 'print_templates' => []];
        $failures = [];

        foreach ($batch['results'] as $key => $result) {
            if ($result instanceof GenerationFailedException) {
                $failures[] = $result->getMessage();

                continue;
            }

            array_push($specs['approval_flows'], ...$result['value']['approval_flows']);
            array_push($specs['print_templates'], ...$result['value']['print_templates']);
        }

        $interpreted = $this->interpret($current, $specs, $catalog, $flowCatalog, $pack, true, \App\Domain\Generation\Followthrough\SaidParse::intent((string) $session->intent_text, $current));
        $value = $interpreted['value'] ?? ['approval_flows' => [], 'print_templates' => [], 'data_flows' => [], 'artifact_notes' => []];

        foreach ($failures as $message) {
            $value['artifact_notes'][] = [
                'level' => ValidationIssue::WARNING,
                'code' => 'artifacts.batch_failed',
                'message' => '有一批表单的审批与打印选型没能生成（'.$message.'），可以在确认前手工补上。',
                'path' => null,
                'hint' => null,
            ];
        }

        $blueprint = $current->withMerge($value);
        $blueprint = $this->namedApprovals($session, $current, $blueprint, $catalog);
        $blueprint = $this->mentionApprovals($session, $blueprint, $catalog); // E4：@ 了谁审批 / 抄送给谁，照原话设上
        $blueprint = self::approverFields($blueprint);
        $blueprint = self::stepDefaults($current, $blueprint);
        $blueprint = $this->dashboardDesigner?->design($session, $blueprint) ?? $blueprint;
        $this->announceItems($session, $value);

        return $this->sessions->completeGeneration($session, Stage::Artifacts, $blueprint, $session->user_id);
    }

    /**
     * 按模块把表单分批，一批不超过 MAX_FORMS_PER_BATCH 张。
     *
     * 按模块切而不是按顺序切：同一个模块里的单据往往共用一套审批口径（作业票
     * 都要安全会签），拆散了模型就得在每一批里重新判断一次，答案还不一定一致。
     *
     * @param  bool  $byExpert  多专家时一批只放一位专家的表单：审批口径是行业知识，混在一批里会互相带偏
     * @return array<int, array<int, array>>
     */
    private function batches(Blueprint $blueprint, bool $byExpert = false): array
    {
        $columns = $blueprint->formColumns();

        if (count($columns) <= self::MAX_FORMS_PER_BATCH) {
            return [$columns];
        }

        $byModule = [];

        foreach ($columns as $column) {
            $byModule[(string) ($column['module'] ?? '')][] = $column;
        }

        $batches = [];
        $current = [];

        if ($byExpert) {
            uasort($byModule, static fn (array $a, array $b): int => ($a[0]['expert_id'] ?? 0) <=> ($b[0]['expert_id'] ?? 0));
        }

        $expert = null;

        foreach ($byModule as $moduleColumns) {
            if ($byExpert && $expert !== ($moduleColumns[0]['expert_id'] ?? 0)) {
                $expert = $moduleColumns[0]['expert_id'] ?? 0;

                if ($current !== []) {
                    $batches[] = $current;
                    $current = [];
                }
            }

            foreach (array_chunk($moduleColumns, self::MAX_FORMS_PER_BATCH) as $chunk) {
                // 一个模块自己就超过一批时，多出来的独立成批，不去凑满别人
                if (count($chunk) === self::MAX_FORMS_PER_BATCH) {
                    $batches[] = $chunk;

                    continue;
                }

                if ($current !== [] && count($current) + count($chunk) > self::MAX_FORMS_PER_BATCH) {
                    $batches[] = $current;
                    $current = [];
                }

                array_push($current, ...$chunk);
            }
        }

        if ($current !== []) {
            $batches[] = $current;
        }

        return $batches;
    }

    /**
     * 单批的输出。这里只挡「这一批自己就能看出来的错」：骨架编造、越界指到
     * 别批的表单。真正的展开与覆盖度检查要等所有批次合并之后才做得准。
     *
     * @param  array<string, int>  $allowedKeys
     * @return array{value: array{approval_flows: array<int, array>, print_templates: array<int, array>}|null, validation: ValidationResult}
     */
    private function interpretBatch(array $json, array $allowedKeys, PatternCatalog $catalog): array
    {
        $validation = StageContracts::validateShape(Stage::Artifacts, $json);

        if (! $validation->passed()) {
            return ['value' => null, 'validation' => $validation];
        }

        $value = ['approval_flows' => [], 'print_templates' => []];

        foreach (['approval_flows' => AiPattern::KIND_APPROVAL_FLOW, 'print_templates' => AiPattern::KIND_PRINT_TEMPLATE] as $section => $kind) {
            foreach (is_array($json[$section] ?? null) ? $json[$section] : [] as $i => $spec) {
                if (! is_array($spec)) {
                    continue;
                }

                $columnKey = (string) ($spec['columnKey'] ?? '');

                // 越界不算错，丢掉就好：负责那张表的批次自己会处理它
                if (! isset($allowedKeys[$columnKey])) {
                    continue;
                }

                $patternCode = (string) ($spec['patternCode'] ?? '');
                $pattern = $kind === AiPattern::KIND_APPROVAL_FLOW
                    ? $catalog->approval($patternCode)
                    : $catalog->print($patternCode);

                if ($pattern === null) {
                    $validation->add(ValidationIssue::error(
                        $kind === AiPattern::KIND_APPROVAL_FLOW ? 'approval.unknown_pattern' : 'print.unknown_pattern',
                        "骨架 {$patternCode} 不存在。",
                        $section.'.'.$i,
                        'patternCode 必须从我给出的骨架清单里选一个，不要自己编。',
                    ));

                    continue;
                }

                $value[$section][] = $spec;
            }
        }

        return ['value' => $value, 'validation' => $validation];
    }

    /**
     * 这一单实际能用的骨架菜单：通用那套，叠上专家知识包里的行业版式。
     *
     * 风险告知卡、安全生产管理协议这类东西的纸面版式是行业知识，不该写死在
     * 代码里；但展开网格的积木（标题、左右栏、长文行）是平台能力，两边拼起来
     * 才是一份完整菜单。
     */
    private function catalogFor(AiGenSession $session): PatternCatalog
    {
        return $this->patterns->withExpertTemplates($session->knowledgePack()->printTemplates());
    }

    /**
     * 这一单能用的数据流版式。
     *
     * 没挂专家就是空的，这一段直接不出 —— 不知道是什么行业的时候，
     * 本来就说不出该盯哪几个数。
     */
    private function dataFlowCatalogFor(AiGenSession $session): DataFlowCatalog
    {
        $pack = $session->knowledgePack();
        $catalog = $this->dataFlows->withExpertFlows($pack->dataFlows());

        // 契约 17 · A6 通用模式：没挂专家时按已生成的表单现推「按分类统计」的报表，驾驶舱 / 聚合页随之推导（AG2）
        // 只有子专家、没有主专家时，通用做出来的那部分表单同样没有版式可用，一并现推
        if (($pack->isEmpty() || ($session->isStudio() && ExpertTeam::lead($session) === null)) && \App\Domain\Expert\GenericMode::dataFlowsEnabled()) {
            $catalog = $catalog->withExpertFlows(\App\Domain\Generation\Artifacts\GenericDataFlows::definitions($this->blueprints->latest($session)));
        } elseif (! $pack->isEmpty() && \App\Domain\Expert\GenericMode::dataFlowsEnabled()) {
            // W2：专家模式下行业版式没覆盖到的模块（一级分组）按字段各补一张主报表（最多 8 张，排在行业版式后面），
            // 免得「设备」「相关方」这些模块一张报表都没有。纯规则推断，不多调模型。
            $catalog = $catalog->withExpertFlows(\App\Domain\Generation\Artifacts\ReportInference::supplement($this->blueprints->latest($session), $pack->dataFlows(), 8));
        }

        return $catalog;
    }

    /**
     * 这批表单归哪几位专家（去重，按出现顺序）。没有专家时为空。
     *
     * @param  array<int, array>  $columns
     * @return array<int, int>
     */
    private function ownersOf(AiGenSession $session, array $columns): array
    {
        $known = array_column(ExpertTeam::roster($session), 'expert_id');
        $lead = ExpertTeam::lead($session)['expert_id'] ?? null;
        $owners = array_map(static function (array $c) use ($known, $lead): ?int {
            $id = isset($c['expert_id']) ? (int) $c['expert_id'] : null;

            return $id !== null && in_array($id, $known, true) ? $id : $lead;
        }, $columns);

        return array_values(array_unique(array_filter($owners, static fn (?int $id): bool => $id !== null)));
    }

    /** 这一批由哪位专家把关：带上他的身份，审批会签、单据版式按他那一行的规矩来 */
    private function expertNote(AiGenSession $session, ?int $expertId): string
    {
        foreach (ExpertTeam::roster($session) as $expert) {
            if ($expert['expert_id'] === $expertId) {
                return "\n这一批表单由「{$expert['name']}」负责，审批与打印按他所在行业的规矩选：\n".mb_substr($expert['persona'], 0, 400);
            }
        }

        return '';
    }

    /**
     * 知识包对这批表单的审批 / 打印建议。
     *
     * @param  array<int, array>  $columns
     */
    private function hintsText(KnowledgePack $pack, array $columns): string
    {
        if ($pack->isEmpty()) {
            return '';
        }

        $lines = [];

        foreach ($columns as $column) {
            $key = (string) ($column['key'] ?? '');
            $name = (string) ($column['name'] ?? '');
            $form = $pack->formByKeyOrName($key, $name);

            if ($form === null) {
                continue;
            }

            $parts = [];

            if (trim((string) ($form['approval_hint'] ?? '')) !== '') {
                $parts[] = '审批：'.$form['approval_hint'];
            }

            if (trim((string) ($form['print_hint'] ?? '')) !== '') {
                $parts[] = '打印：'.$form['print_hint'];
            }

            if ($parts !== []) {
                $lines[] = '- '.$key.'（'.$name.'）'.implode('；', $parts);
            }
        }

        return implode("\n", $lines);
    }

    /**
     * 人工改选骨架或改参数后重新展开。
     *
     * 传的是「选型 + 参数」而不是展开后的图 —— 前端就地编辑的是骨架和参数，
     * 展开结果始终由服务端生成，这样人工路径和 AI 路径产出的结构完全一致。
     *
     * @param  array<int, array>  $approvalFlows
     * @param  array<int, array>  $printTemplates
     *
     * @throws BlueprintValidationException
     * @throws StageConflictException
     */
    public function update(
        AiGenSession $session,
        array $approvalFlows,
        array $printTemplates,
        bool $confirm = false,
        ?int $userId = null,
        ?array $dataFlows = null,
    ): AiGenBlueprint {
        if ($session->stage !== Stage::Artifacts) {
            throw StageConflictException::wrongStage($session->stage, Stage::Artifacts);
        }

        $current = $this->blueprints->latest($session);
        $interpreted = $this->interpret($current, [
            'approval_flows' => $approvalFlows,
            'print_templates' => $printTemplates,
            // 没传就沿用蓝图里现有的：人工改审批和打印时不该顺手把报表清空
            'data_flows' => $dataFlows ?? $this->specsFrom($current)['data_flows'],
        ], $this->catalogFor($session), $this->dataFlowCatalogFor($session), $session->knowledgePack());

        if (! $interpreted['validation']->passed()) {
            throw BlueprintValidationException::of($interpreted['validation']);
        }

        // 首次生成时打过标记的系统：重新展开出来的审批步骤同样补上可填项、暂停、退回；没标记的原样返回
        $blueprint = StepDefaults::applyWithNotes($current->withMerge($interpreted['value']), $current);
        $record = $this->blueprints->save($session, Stage::Artifacts, $blueprint, 'human', $userId);

        if ($confirm) {
            $this->confirm($session, $userId);
        }

        return $record;
    }

    /**
     * 按已有的选型与参数重新展开一遍，不调模型。
     *
     * 字段被改动之后，审批流里的人员字段引用、打印模板里的单元格绑定都可能失效，
     * 必须重新展开；但选型（走哪种审批、几级）是上一轮已经定下来的业务判断，
     * 没有理由再花一次 token 让模型重新猜一遍，猜出来的还可能和上次不一样。
     *
     * @throws BlueprintValidationException
     */
    public function reexpand(AiGenSession $session, ?int $userId = null): AiGenBlueprint
    {
        $session = $this->sessions->beginGeneration($session, Stage::Artifacts);

        $current = $this->blueprints->latest($session);
        $interpreted = $this->interpret(
            $current,
            $this->specsFrom($current),
            $this->catalogFor($session),
            $this->dataFlowCatalogFor($session),
            $session->knowledgePack(),
            // 这一步之前生成的系统蓝图里根本没有数据流这个概念，让它们借重新展开补上一次
            true,
            \App\Domain\Generation\Followthrough\SaidParse::intent((string) $session->intent_text, $current),
        );

        if (! $interpreted['validation']->passed()) {
            $this->sessions->failGeneration($session, '审批流与打印模板重新展开失败。');

            throw BlueprintValidationException::of($interpreted['validation']);
        }

        $value = $interpreted['value'];
        $value['approval_flows'] = $this->preserveFrozenFlows($current, $value['approval_flows']);

        $blueprint = StepDefaults::applyWithNotes($current->withMerge($value), $current);

        return $this->sessions->completeGeneration($session, Stage::Artifacts, $blueprint, $userId);
    }

    /**
     * 被 AI 逐节点改过的审批流原样留下。
     *
     * 重新展开是按「骨架 + 参数」算出来的，它不知道用户刚刚把第二级换成了安全
     * 管理员会签 —— 不保护的话，这次改动会在下一次字段变更时被骨架默认值悄悄
     * 覆盖回去，用户只会看到「我改过的东西自己变回去了」。
     *
     * @param  array<int, array>  $rebuilt
     * @return array<int, array>
     */
    private function preserveFrozenFlows(Blueprint $current, array $rebuilt): array
    {
        $frozen = [];

        foreach ($current->approvalFlows() as $flow) {
            if (($flow['__frozen'] ?? false) === true) {
                $frozen[(string) ($flow['__columnKey'] ?? '')] = $flow;
            }
        }

        if ($frozen === []) {
            return $rebuilt;
        }

        foreach ($rebuilt as $i => $flow) {
            $key = (string) ($flow['__columnKey'] ?? '');

            if (isset($frozen[$key])) {
                // 表单可能被改名了，名字跟上新的，其余照旧
                $rebuilt[$i] = array_replace($frozen[$key], ['form_name' => $flow['form_name'] ?? $frozen[$key]['form_name'] ?? '']);
                unset($frozen[$key]);
            }
        }

        // 骨架这一轮没能展开出来（比如参数引用的字段被删了）但被冻结过的，也别丢
        foreach ($frozen as $flow) {
            $rebuilt[] = $flow;
        }

        return array_values($rebuilt);
    }

    /**
     * 从蓝图里反推出选型与参数，供重新展开使用。
     *
     * @return array{approval_flows: array<int, array>, print_templates: array<int, array>, data_flows: array<int, array>}
     */
    public function specsFrom(Blueprint $blueprint): array
    {
        $flows = [];

        foreach ($blueprint->approvalFlows() as $flow) {
            $flows[] = [
                'columnKey' => (string) ($flow['__columnKey'] ?? ''),
                'patternCode' => (string) ($flow['pattern_code'] ?? ''),
                'params' => is_array($flow['params'] ?? null) ? $flow['params'] : [],
            ];
        }

        $templates = [];

        foreach ($blueprint->printTemplates() as $template) {
            $templates[] = [
                'columnKey' => (string) ($template['__columnKey'] ?? ''),
                'patternCode' => (string) ($template['pattern_code'] ?? ''),
                'name' => (string) ($template['name'] ?? ''),
                'params' => is_array($template['params'] ?? null) ? $template['params'] : [],
            ];
        }

        $dataFlows = [];

        foreach ($blueprint->dataFlows() as $flow) {
            $dataFlows[] = [
                'columnKey' => (string) ($flow['__columnKey'] ?? ''),
                'flowCode' => (string) ($flow['pattern_code'] ?? ''),
                'name' => (string) ($flow['name'] ?? ''),
                'params' => is_array($flow['params'] ?? null) ? $flow['params'] : [],
            ];
        }

        return ['approval_flows' => $flows, 'print_templates' => $templates, 'data_flows' => $dataFlows];
    }

    /**
     * 确认产物阶段。
     *
     * 一份都没生成也允许通过 —— 确实有些系统不需要审批和打印，
     * 强行拦住只会逼用户去编一个用不上的审批流。
     */
    public function confirm(AiGenSession $session, ?int $userId = null): AiGenSession
    {
        return $this->sessions->confirmStage($session, $userId);
    }

    // ---------- 内部 ----------

    /** E4：用户在输入框里 @ 的审批人、抄送人，首次生成就按原话设好；设不上的由发布前核实（ApproverCheck）说清楚 */
    private function mentionApprovals(AiGenSession $session, Blueprint $blueprint, PatternCatalog $catalog): Blueprint
    {
        $r = \App\Domain\Composer\MentionWishes::enforce($session, $blueprint, new \App\Domain\Generation\Modify\BlueprintPatcher($catalog));
        if ($r['notes'] === []) {
            return $r['blueprint'];
        }
        $notes = is_array($r['blueprint']->get('artifact_notes')) ? $r['blueprint']->get('artifact_notes') : [];
        foreach ($r['notes'] as $n) {
            $notes[] = ['level' => ValidationIssue::INFO, 'code' => 'approval.named_by_mention', 'message' => $n, 'path' => 'approval_flows', 'hint' => null];
        }

        return $r['blueprint']->with('artifact_notes', $notes);
    }

    /**
     * 复测 F11 · 阻塞②（生成侧）：建系统第一次展开产物后，客户第一句点名的审批角色、金额档位要真的落进审批流。
     * 只补蓝本里确定没有的；补不了的不硬补，由完成回复里的「还没做到」照实说。
     */
    private function namedApprovals(AiGenSession $session, Blueprint $current, Blueprint $blueprint, PatternCatalog $catalog): Blueprint
    {
        if (! self::infersDocRules($current, true) || trim((string) $session->intent_text) === '') {
            return $blueprint;
        }
        try {
            // 复测 F17：模型兜底抽准了的那几句按标准说法认
            $r = \App\Domain\Generation\Followthrough\NamedApprovals::enforce($blueprint, \App\Domain\Generation\Followthrough\SaidParse::intent((string) $session->intent_text, $current), new \App\Domain\Generation\Modify\BlueprintPatcher($catalog));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('ai.named_approvals.failed', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return $blueprint;
        }
        if ($r['notes'] === []) {
            return $r['blueprint'];
        }
        $notes = is_array($r['blueprint']->get('artifact_notes')) ? $r['blueprint']->get('artifact_notes') : [];
        foreach ($r['notes'] as $n) {
            $notes[] = ['level' => ValidationIssue::INFO, 'code' => 'approval.named_by_customer', 'message' => $n, 'path' => 'approval_flows', 'hint' => null];
        }

        return $r['blueprint']->with('artifact_notes', $notes);
    }

    /**
     * 复测 F12（会话 82）：主流程上按人员项审的那一步，人员项没填时平台会自动跳过（等于没人审就过了，生成规则跟着触发）。
     * 那个人员项设成必填，提交时就得选人。
     */
    private static function approverFields(Blueprint $blueprint): Blueprint
    {
        try {
            $r = \App\Domain\Generation\Followthrough\ApproverFields::requireTopLevel($blueprint);
        } catch (\Throwable) {
            return $blueprint;
        }
        if ($r['labels'] === [] && ($r['amounts'] ?? []) === [] && ($r['self_defaults'] ?? []) === []) {
            return $r['blueprint'];
        }
        $notes = is_array($r['blueprint']->get('artifact_notes')) ? $r['blueprint']->get('artifact_notes') : [];
        if ($r['labels'] !== []) {
            $notes[] = ['level' => ValidationIssue::INFO, 'code' => 'approval.approver_field_required', 'path' => 'approval_flows', 'hint' => null,
                'message' => '审批要按单子上选的人来审，这几项设成了必填（空着的话平台会自动跳过这一步，等于没人审就通过）：'.implode('、', $r['labels']).'。'];
        }
        // 复测 F22（HK22）：分档用的金额项空着时单子会直接通过，设成了必填
        if (($r['amounts'] ?? []) !== []) {
            $notes[] = ['level' => ValidationIssue::INFO, 'code' => 'approval.tier_field_required', 'path' => 'approval_flows', 'hint' => null,
                'message' => '审批按这几项的金额分档，设成了必填（空着的话哪一档都不走，单子会直接通过）：'.implode('、', $r['amounts']).'。'];
        }
        if (($r['self_defaults'] ?? []) !== []) {
            $notes[] = ['level' => ValidationIssue::INFO, 'code' => 'approval.approver_not_self', 'path' => 'approval_flows', 'hint' => null,
                'message' => '这几项是审批人，不默认填当前登录人（不然提交的人就是审批人，一提交就通过），由提交的人选：'.implode('、', $r['self_defaults']).'。'];
        }

        return $r['blueprint']->with('artifact_notes', $notes);
    }

    /**
     * 审批步骤的可填项、找不到人时暂停、退回（2026-12-25）：只给第一次展开的系统打标记并补上，
     * 以前生成的系统再走到这里（重新生成产物）也和原来一样。
     */
    private static function stepDefaults(Blueprint $current, Blueprint $blueprint): Blueprint
    {
        return StepDefaults::applyWithNotes(self::infersDocRules($current, true) ? StepDefaults::mark($blueprint) : $blueprint, $current);
    }

    /**
     * 狠测 M2：只有建系统第一次展开产物才按业务推断生成规则、补点名的审批分档、按采纳答案改审批。
     *
     * 复测 F23（HK23 · G-3）：以前用「蓝本里还没有审批流」推断「第一次」——目录阶段「加一张赊销申请单」会留下一条
     * 空节点的审批流（字段还没生成、展不开），第一次展开就被当成「已经展开过」，首句的生成规则、点名的分档、
     * 采纳答案的修正全被跳过。现在按明确的标记判断：展开过一次就记 artifacts_expanded（和 data_flows_seeded 一样，
     * 由第一次展开写进蓝本）。两个标记都没有的老蓝本，才退回看「有没有真的审批 / 打印」，空节点的审批流不算有审批。
     */
    public static function infersDocRules(Blueprint $blueprint, bool $seedDataFlows): bool
    {
        if (! $seedDataFlows || $blueprint->get('data_flows_seeded', false) || $blueprint->get('artifacts_expanded', false)) {
            return false;
        }
        foreach ($blueprint->approvalFlows() as $flow) {
            if (is_array($flow) && is_array($flow['flow']['nodes'] ?? null) && $flow['flow']['nodes'] !== []) {
                return false;
            }
        }

        return $blueprint->printTemplates() === [];
    }

    /**
     * @param  bool  $seedDataFlows  没有数据流选型时是否按知识包自动铺一遍。
     *                               只在这份蓝图还没铺过时为 true —— 铺过之后用户可能刚
     *                               把某条流删掉，再自动铺回去就成了「删不掉的报表」
     * @return array{value: array|null, validation: ValidationResult}
     */
    private function interpret(
        Blueprint $blueprint,
        array $json,
        PatternCatalog $catalog,
        DataFlowCatalog $flowCatalog,
        KnowledgePack $pack,
        bool $seedDataFlows = false,
        string $intent = '',
    ): array {
        $validation = StageContracts::validateShape(Stage::Artifacts, $json);

        if (! $validation->passed()) {
            return ['value' => null, 'validation' => $validation];
        }

        // 展开必须用同一份菜单：模型是从 $catalog 里选的 risk_notice_card，
        // 拿注入的通用目录去查就会「骨架不存在」，行业版式一个都落不下来
        $flows = $this->buildApprovalFlows($blueprint, $json['approval_flows'] ?? [], $validation, $catalog);
        // 复测 F5 · G4：追问卡里采纳了「需要设备主管确认」，第一步却是维修工本人 —— 建系统第一次展开时按答案改对（只在把握大时）
        $approvalNotes = [];
        if (self::infersDocRules($blueprint, $seedDataFlows)) {
            $fix = \App\Domain\Generation\Followthrough\ApprovalAnswers::apply($blueprint, $flows, \App\Domain\Generation\Followthrough\Followthrough::adopted($blueprint));
            [$flows, $approvalNotes] = [$fix['flows'], $fix['fixed']];
        }
        // W3：打印的签字栏要按审批步骤排，展开时得看得到刚建好的审批流
        $templates = $this->buildPrintTemplates($blueprint->with('approval_flows', $flows), $json['print_templates'] ?? [], $validation, $catalog);

        $dataSpecs = is_array($json['data_flows'] ?? null) ? $json['data_flows'] : [];
        $seed = $seedDataFlows && ! $blueprint->get('data_flows_seeded', false);

        if ($dataSpecs === [] && $seed) {
            $dataSpecs = $this->defaultDataFlowSpecs($blueprint, $flowCatalog, $pack);
        }

        // 模型这一轮没提数据流（分批时根本没问它，单批时也常漏）而且早就铺过一次：
        // 沿用蓝图里现有的报表，而不是当成「一条都不要」。否则加一张表单触发的重跑
        // 会把所有报表、驾驶舱、聚合页连同它们的分组一起清光。用户删过的报表已经不在
        // 蓝图里，这里不会把它们带回来。人工路径（update）传空数组就是真的要清空，不走这里。
        if ($dataSpecs === [] && $seedDataFlows) {
            $dataSpecs = $this->specsFrom($blueprint)['data_flows'];
        }

        $dataFlows = $this->buildDataFlows($blueprint, $dataSpecs, $validation, $flowCatalog);

        // 仪表盘和聚合页跟着报表走：报表变了它们就重新推导一遍，见 PageBuilder
        $pages = (new PageBuilder)->build($blueprint, $dataFlows);

        // R2 单据生成规则：建系统时按业务推断一遍，以后每次展开只对齐字段（见 DocRuleStage）
        // 狠测 M2：按业务推断只在建系统第一次展开产物时做（还没铺过报表、也还没有审批 / 打印）。
        // 对话里改报表、改审批后的重新展开不再推断 —— 以前已发布的系统改一张报表就悄悄多出 5 条自动生成规则
        // 复测 F5 · G4：追问卡里采纳的「勾了异常自动生成维修单」也在第一次展开时照着建
        // 复测 F14（HK14 · N2）：客户第一句原话里的「X 怎样了自动生成 Y」也照着建（以前只看追问卡里采纳的）；
        // 客户没说过、按名字推断的不再自动建，只进「建议」（doc_rules.suggest），完成回复里写明、等客户确认
        $said = \App\Domain\Generation\Followthrough\Followthrough::adopted($blueprint);
        if (trim($intent) !== '') {
            $said[] = $intent;
        }
        $docRules = \App\Domain\Generation\DocRules\DocRuleStage::run($blueprint, self::infersDocRules($blueprint, $seedDataFlows), $said, true);
        $docNotes = \App\Domain\Generation\DocRules\DocRuleStage::issues([...$approvalNotes, ...$docRules['doc_rule_notes']]);
        // 复测 F13（HK13 阻塞②）：挂起后补配的结果单独打标记，RunPipelineJob 做完时读出来说给客户（以前只躺在右侧提示里）
        $pendingRule = is_array($docRules['doc_rule_pending'] ?? null) ? $docRules['doc_rule_pending'] : [];
        $docNotes = [
            ...$docNotes,
            ...\App\Domain\Generation\DocRules\DocRuleStage::issues(array_values(array_filter((array) ($pendingRule['unmet'] ?? []), 'is_string')), 'doc_rules.pending_unmet'),
            ...\App\Domain\Generation\DocRules\DocRuleStage::issues(array_values(array_filter((array) ($pendingRule['info'] ?? []), 'is_string')), 'doc_rules.pending_done'),
            ...\App\Domain\Generation\DocRules\DocRuleStage::issues(array_values(array_filter((array) ($docRules['doc_rule_suggestions'] ?? []), 'is_string')), 'doc_rules.suggest'),
        ];
        unset($docRules['doc_rule_notes'], $docRules['doc_rule_pending'], $docRules['doc_rule_suggestions']);

        return [
            'value' => $docRules + [
                'approval_flows' => $flows,
                'print_templates' => $templates,
                'data_flows' => $dataFlows,
                'columns' => $pages['columns'],
                'dashboards' => $pages['dashboards'],
                'aggregate_pages' => $pages['aggregate_pages'],
                // 铺过一次就记一笔：之后用户删掉的报表不会在下一次重新展开时自己长回来
                'data_flows_seeded' => $seed || (bool) $blueprint->get('data_flows_seeded', false),
                // 复测 F23（HK23 · G-3）：展开过一次的明确标记（infersDocRules 认它，不再看有没有审批流）
                'artifacts_expanded' => true,
                'artifact_notes' => [...$validation->toArray()['issues'], ...$docNotes],
            ],
            'validation' => $validation,
        ];
    }

    /**
     * 没有模型选型时，按知识包把能铺的都铺上。
     *
     * 分批生成时模型根本没被问过数据流（问了每批各出一份，合起来全是重复），
     * 单批时模型也可能干脆不输出这一段。但「这个行业该盯哪几个数」是知识包已经
     * 写死的东西 —— 版式指名的那张表单在这套系统里存在，这条流就该出。
     *
     * @return array<int, array>
     */
    private function defaultDataFlowSpecs(Blueprint $blueprint, DataFlowCatalog $flowCatalog, KnowledgePack $pack): array
    {
        $specs = [];

        foreach ($flowCatalog->all() as $code => $definition) {
            $columnKey = $this->resolveDataFlowColumn($blueprint, $pack, (string) ($definition['source']['form_key'] ?? ''));

            if ($columnKey === null) {
                continue;
            }

            $specs[] = ['flowCode' => $code, 'columnKey' => $columnKey];
        }

        return $specs;
    }

    /**
     * 版式指名的那张表单，在这套系统里对应哪个栏目。
     *
     * 先按 key 直接找 —— 目录阶段通常沿用了蓝本的 key；找不到再按蓝本里那张表的
     * 中文名找，模型改 key 的时候名字一般是照抄的。
     */
    private function resolveDataFlowColumn(Blueprint $blueprint, KnowledgePack $pack, string $formKey): ?string
    {
        if ($formKey === '') {
            return null;
        }

        if ($blueprint->isFormColumn($formKey)) {
            return $formKey;
        }

        $baseline = $pack->form($formKey);
        $name = (string) ($baseline['name'] ?? '');

        if ($name === '') {
            return null;
        }

        foreach ($blueprint->formColumns() as $candidate) {
            if ((string) ($candidate['name'] ?? '') === $name) {
                return (string) ($candidate['key'] ?? '');
            }
        }

        return null;
    }

    /**
     * @param  array<int, array>  $specs
     * @return array<int, array>
     */
    private function buildDataFlows(
        Blueprint $blueprint,
        array $specs,
        ValidationResult $validation,
        DataFlowCatalog $flowCatalog,
    ): array {
        $built = [];
        $seen = [];

        foreach ($specs as $i => $spec) {
            if (! is_array($spec)) {
                continue;
            }

            $path = 'data_flows.'.$i;
            $flowCode = (string) ($spec['flowCode'] ?? $spec['patternCode'] ?? '');
            $definition = $flowCatalog->get($flowCode);

            if ($definition === null) {
                $validation->add(ValidationIssue::error(
                    'data_flow.unknown_pattern',
                    "数据流版式 {$flowCode} 不存在。",
                    $path,
                    'flowCode 必须从我给出的数据流版式清单里选一个，不要自己编。',
                ));

                continue;
            }

            if (isset($seen[$flowCode])) {
                $validation->add(ValidationIssue::warning(
                    'data_flow.duplicate',
                    "数据流版式 {$flowCode} 出现了两次，只保留第一条。",
                    $path,
                ));

                continue;
            }

            $columnKey = (string) ($spec['columnKey'] ?? '');
            $column = $blueprint->findColumn($columnKey);

            if (! $blueprint->isFormColumn($columnKey)) {
                $validation->add(ValidationIssue::warning(
                    'data_flow.unknown_column',
                    "数据流「{$definition['name']}」的数据源 {$columnKey} 不是一张表单，已跳过。",
                    $path,
                ));

                continue;
            }

            $fields = $blueprint->fields($columnKey);

            if ($fields === []) {
                $validation->add(ValidationIssue::warning(
                    'data_flow.no_fields',
                    '表单「'.($column['name'] ?? $columnKey).'」还没有字段，数据流已跳过。',
                    $path,
                ));

                continue;
            }

            $formName = (string) ($column['name'] ?? $columnKey);
            $params = is_array($spec['params'] ?? null) ? $spec['params'] : [];
            // 模型这一轮重新点了同一张报表但没带参数：对话里改过的版式（params.definition）沿用，不被知识包原版式盖回去
            if (! isset($params['definition'])) {
                foreach ($blueprint->dataFlows() as $existing) {
                    if ((string) ($existing['pattern_code'] ?? '') === $flowCode && (string) ($existing['__columnKey'] ?? '') === $columnKey
                        && is_array($existing['params']['definition'] ?? null)) {
                        $params = $existing['params'] + $params;
                    }
                }
            }
            // 对话里改过 / 新搭的报表（ReportSpec）：版式、调度、优先级都以 params.definition 为准
            if (is_array($params['definition'] ?? null) && ($params['definition']['steps'] ?? []) !== []) {
                $definition = $params['definition'] + $definition;
            } elseif (($definition['inferred'] ?? false) === true) {
                // 按字段推断出来的报表（ReportInference）：把版式存进 params，以后对话里改、重新展开都不依赖当时的推断结果
                $params['definition'] = $definition;
            }
            $outcome = (new DataFlowBuilder)->build($definition, $params, $fields, $columnKey, $formName);

            foreach ($outcome['notes'] as $note) {
                $validation->add(ValidationIssue::warning($note['code'], $note['message'], $path));
            }

            if ($outcome['data']['nodes'] === []) {
                continue;
            }

            $name = trim((string) ($spec['name'] ?? '')) ?: (string) $definition['name'];
            $shape = DataFlowBuilder::validate($outcome['data'], $name);

            if (! $shape->passed()) {
                // 和审批/打印一样：展开出来的图不合法是我们的版式有问题，回灌模型也改不动
                foreach ($shape->errors() as $issue) {
                    $validation->add(ValidationIssue::warning($issue->code, $issue->message, $path));
                }

                continue;
            }

            $seen[$flowCode] = true;
            $built[] = [
                '__columnKey' => $columnKey,
                'form_name' => $formName,
                'pattern_code' => $flowCode,
                'name' => mb_substr($name, 0, 128),
                'kind' => (string) ($definition['kind'] ?? 'report'),
                'priority' => (int) ($definition['priority'] ?? 999),
                'schedule' => (string) ($definition['schedule'] ?? 'daily_1'),
                'dataset_name' => (string) ($definition['output']['dataset_name'] ?? $name),
                'params' => $params,
                'slots' => $outcome['slots'],
                'data' => $outcome['data'],
            ];
        }

        // 额度真正的把关在数据工厂那边，这里只是不让一份庞大的知识包铺出三十张报表
        usort($built, static fn (array $a, array $b): int => $a['priority'] <=> $b['priority']);

        $limit = self::dataFlowLimit(count($blueprint->formColumns()));

        if (count($built) > $limit) {
            $dropped = array_slice($built, $limit);
            $built = array_slice($built, 0, $limit);

            $validation->add(ValidationIssue::warning(
                'data_flow.truncated',
                '数据流超过 '.$limit.' 条，按优先级保留前面的，'
                .implode('、', array_column($dropped, 'name')).' 没有生成。',
                'data_flows',
            ));
        }

        return $built;
    }

    /**
     * @param  array<int, array>  $specs
     * @return array<int, array>
     */
    private function buildApprovalFlows(
        Blueprint $blueprint,
        array $specs,
        ValidationResult $validation,
        PatternCatalog $catalog,
    ): array {
        $flowFormKeys = array_column($blueprint->flowFormColumns(), 'key');
        $built = [];
        $seen = [];

        foreach ($specs as $i => $spec) {
            $path = 'approval_flows.'.$i;
            $columnKey = (string) ($spec['columnKey'] ?? '');
            $column = $blueprint->findColumn($columnKey);

            if ($column === null) {
                $validation->add(ValidationIssue::warning(
                    'approval.unknown_column',
                    "审批流指向的栏目 {$columnKey} 不存在，已跳过。",
                    $path,
                ));

                continue;
            }

            if (($column['node_type'] ?? '') !== 'flow_form') {
                // 普通表单没有提交审批的入口，配了审批流也永远不会触发
                $validation->add(ValidationIssue::warning(
                    'approval.not_flow_form',
                    '表单「'.($column['name'] ?? $columnKey).'」不是流程表单，不能配审批流，已跳过。',
                    $path,
                ));

                continue;
            }

            if (isset($seen[$columnKey])) {
                $validation->add(ValidationIssue::warning(
                    'approval.duplicate',
                    '表单「'.($column['name'] ?? $columnKey).'」有多份审批流，只保留第一份。',
                    $path,
                ));

                continue;
            }

            $patternCode = (string) ($spec['patternCode'] ?? '');
            $pattern = $catalog->approval($patternCode);

            if ($pattern === null) {
                $validation->add(ValidationIssue::error(
                    'approval.unknown_pattern',
                    "审批骨架 {$patternCode} 不存在。",
                    $path,
                    'patternCode 必须从我给出的审批骨架清单里选一个，不要自己编。',
                ));

                continue;
            }

            $formName = (string) ($column['name'] ?? $columnKey);
            $outcome = (new ApprovalFlowBuilder)->build(
                $pattern,
                is_array($spec['params'] ?? null) ? $spec['params'] : [],
                $blueprint->fields($columnKey),
                $formName,
            );

            foreach ($outcome['notes'] as $note) {
                $validation->add(ValidationIssue::warning($note['code'], $note['message'], $path));
            }

            $shape = ApprovalFlowBuilder::validate($outcome['flow'], $formName);

            if (! $shape->passed()) {
                // 展开出来的图不合法说明是我们的骨架或参数解析有问题，不是模型的错，
                // 回灌给模型也改不动 —— 记成警告并跳过，让 precheck 阶段提示人工处理
                foreach ($shape->errors() as $issue) {
                    $validation->add(ValidationIssue::warning($issue->code, $issue->message, $path));
                }

                continue;
            }

            $seen[$columnKey] = true;
            $built[] = [
                // column_id / system_id 是导入建出栏目后才有的自增 id，这里只留 key
                '__columnKey' => $columnKey,
                'form_name' => $formName,
                'pattern_code' => $patternCode,
                'params' => is_array($spec['params'] ?? null) ? $spec['params'] : [],
                'flow' => $outcome['flow'],
            ];
        }

        $missing = array_values(array_diff($flowFormKeys, array_keys($seen)));

        foreach ($missing as $columnKey) {
            $column = $blueprint->findColumn((string) $columnKey);

            $validation->add(ValidationIssue::warning(
                'approval.flow_form_uncovered',
                '流程表单「'.($column['name'] ?? $columnKey).'」没有审批流，导入后提交将无人审批。',
                'columns',
            ));
        }

        return $built;
    }

    /**
     * @param  array<int, array>  $specs
     * @return array<int, array>
     */
    private function buildPrintTemplates(
        Blueprint $blueprint,
        array $specs,
        ValidationResult $validation,
        PatternCatalog $catalog,
    ): array {
        $built = [];
        $seen = [];

        foreach ($specs as $i => $spec) {
            $path = 'print_templates.'.$i;
            $columnKey = (string) ($spec['columnKey'] ?? '');
            $column = $blueprint->findColumn($columnKey);

            if (! $blueprint->isFormColumn($columnKey)) {
                $validation->add(ValidationIssue::warning(
                    'print.unknown_column',
                    "打印模板指向的栏目 {$columnKey} 不是一张表单，已跳过。",
                    $path,
                ));

                continue;
            }

            $fields = $blueprint->fields($columnKey);

            if ($fields === []) {
                $validation->add(ValidationIssue::warning(
                    'print.no_fields',
                    '表单「'.($column['name'] ?? $columnKey).'」还没有字段，打印模板已跳过。',
                    $path,
                ));

                continue;
            }

            $patternCode = (string) ($spec['patternCode'] ?? '');
            $pattern = $catalog->print($patternCode);

            if ($pattern === null) {
                $validation->add(ValidationIssue::error(
                    'print.unknown_pattern',
                    "打印骨架 {$patternCode} 不存在。",
                    $path,
                    'patternCode 必须从我给出的打印骨架清单里选一个，不要自己编。',
                ));

                continue;
            }

            $formName = (string) ($column['name'] ?? $columnKey);
            $params = \App\Domain\Generation\Artifacts\PrintLayout::enrich($blueprint, $columnKey, $patternCode, is_array($spec['params'] ?? null) ? $spec['params'] : []);
            $outcome = (new PrintTemplateBuilder)->build($pattern, $params, $fields, $formName);

            foreach ($outcome['notes'] as $note) {
                $validation->add(ValidationIssue::warning($note['code'], $note['message'], $path));
            }

            $shape = PrintTemplateBuilder::validate($outcome['data'], $formName);

            if (! $shape->passed()) {
                foreach ($shape->errors() as $issue) {
                    $validation->add(ValidationIssue::warning($issue->code, $issue->message, $path));
                }

                continue;
            }

            $name = trim((string) ($spec['name'] ?? '')) ?: $formName.'打印模板';
            // 同一张表单可以有多份打印模板（正本/副本），但名字不能重
            $seen[$columnKey] = ($seen[$columnKey] ?? 0) + 1;

            $built[] = [
                '__columnKey' => $columnKey,
                'form_name' => $formName,
                'pattern_code' => $patternCode,
                // 平台的 name 上限 128
                'name' => mb_substr($name, 0, 128),
                'is_default' => $seen[$columnKey] === 1,
                'params' => $params,
                'data' => $outcome['data'],
            ];
        }

        return $built;
    }

    /**
     * 给模型看的表单 + 字段清单。
     *
     * 只给它选型需要的信息：字段 key、标签、类型。把整份 fieldSchema 塞进提示词
     * 会瞬间吃掉几万 token，而且里面的 layoutSpan、runtimeState 对选型毫无帮助。
     */
    private function formsText(Blueprint $blueprint, bool $onlyFlowForms): string
    {
        return $this->formsTextFor($blueprint, $blueprint->formColumns(), $onlyFlowForms);
    }

    /**
     * @param  array<int, array>  $columns  只描述这些栏目
     */
    private function formsTextFor(Blueprint $blueprint, array $columns, bool $onlyFlowForms): string
    {
        if ($onlyFlowForms) {
            $columns = array_filter($columns, static fn (array $c): bool => ($c['node_type'] ?? '') === 'flow_form');
        }

        $lines = [];

        foreach ($columns as $column) {
            $columnKey = (string) ($column['key'] ?? '');
            $fields = $blueprint->fields($columnKey);

            if ($fields === []) {
                continue;
            }

            $lines[] = '## '.$columnKey.'：'.($column['name'] ?? '')
                .(($column['node_type'] ?? '') === 'flow_form' ? '（流程表单）' : '');

            $byId = array_column($fields, null, 'id');

            foreach ($fields as $field) {
                $type = (string) ($field['type'] ?? '');
                $line = '  - '.$field['code'].'（'.$field['label'].'，'.$type;

                if ($type === 'number' && ($field['specialSettings']['showThousandsSeparator'] ?? false)) {
                    $line .= '，金额';
                }

                $parentId = $field['parentId'] ?? null;

                if ($parentId !== null) {
                    // 子表列要标出属于哪张子表，否则模型会把它当主表字段放进表头
                    $line .= '，属于子表 '.($byId[$parentId]['code'] ?? '?');
                }

                if (! FieldTypeVocabulary::isDataBearing($type)) {
                    continue;
                }

                $lines[] = $line.'）';
            }
        }

        return implode("\n", $lines);
    }

    /**
     * 把问卷答案翻译成人能读、模型能用的口径清单。
     *
     * 审批阶段最需要这些答案：用户在需求确认里已经回答过「危险作业审批走几级」「事故上报到哪一级」，
     * 但产物阶段过去完全没拿到这些答案，导致 AI 只能瞎猜审批链 —— 这正是安全类系统审批配错的根因。
     */
    private function answersText(Blueprint $blueprint): string
    {
        $answers = $blueprint->answers();

        if ($answers === []) {
            return '';
        }

        // 用 question 的标题和选项 label 把 answer 的 key 翻译成中文，光给 key 模型看不懂
        $questions = [];

        foreach ($blueprint->questions() as $question) {
            $key = (string) ($question['key'] ?? '');

            if ($key === '') {
                continue;
            }

            $optionLabels = [];

            foreach ($question['options'] ?? [] as $option) {
                $optionKey = (string) ($option['key'] ?? '');

                if ($optionKey !== '') {
                    $optionLabels[$optionKey] = (string) ($option['label'] ?? $optionKey);
                }
            }

            $questions[$key] = [
                'title' => (string) ($question['title'] ?? $key),
                'options' => $optionLabels,
            ];
        }

        $lines = [];

        foreach ($answers as $key => $value) {
            $meta = $questions[(string) $key] ?? null;
            $title = $meta['title'] ?? (string) $key;
            $selected = [];

            foreach ((array) $value as $item) {
                $itemKey = (string) $item;
                $selected[] = $meta['options'][$itemKey] ?? $itemKey;
            }

            if ($selected === []) {
                continue;
            }

            $lines[] = '- '.$title.'：'.implode('、', $selected);
        }

        return implode("\n", $lines);
    }
}
