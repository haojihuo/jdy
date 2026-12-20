<?php

namespace App\Domain\Generation\Stages;

use App\Domain\Expert\AgentPool;
use App\Domain\Expert\ExpertTeam;
use App\Domain\Expert\GenericMode;
use App\Domain\Expert\KnowledgePack;
use App\Domain\Expert\OutlinePhase;
use App\Domain\Expert\SessionContextBridge;
use App\Domain\Expert\TeamModules;
use App\Domain\Expert\TeamOutline;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Contract\ColumnTreeNormalizer;
use App\Domain\Generation\Contract\StageContracts;
use App\Domain\Generation\Contract\ValidationIssue;
use App\Domain\Generation\Contract\ValidationResult;
use App\Domain\Generation\Exceptions\BlueprintValidationException;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\GenerationFailedException;
use App\Domain\Generation\GenerationRunner;
use App\Domain\Generation\Prompt\PromptLibrary;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Models\AiGenBlueprint;
use App\Models\AiGenSession;

/**
 * 阶段 3：应用名 + 栏目树。
 *
 * 这是人工介入价值最高的一步 —— 树的形状定了，后面几十张表单的字段都照它生成，
 * 在这里改一个节点比在导入后改一张表单便宜得多。所以生成完一定停下来等确认。
 */
class OutlineService
{
    /** 平台 system_apps.name 上限 50 */
    private const MAX_APP_NAME = 50;

    /**
     * 有专家时的栏目软上限。
     *
     * 一套完整的安全生产管理大约 60 张表单，ERP 更多。定在 150 是「再多就不像
     * 一套系统而像把整个公司塞进一个应用」的分界线，而且只提示不拦。
     */
    private const SOFT_MAX_COLUMNS_WITH_EXPERT = 150;

    public function __construct(
        private readonly GenerationRunner $runner,
        private readonly SessionService $sessions,
        private readonly BlueprintRepository $blueprints,
        private readonly PromptLibrary $prompts,
    ) {}

    /**
     * @throws GenerationFailedException
     * @throws StageConflictException
     */
    public function generate(AiGenSession $session): AiGenBlueprint
    {
        $this->sessions->assertStageReady($session, Stage::Outline);

        $current = $this->blueprints->latest($session);

        if (ExpertTeam::hasMembers($session)) {
            $current = $current->with('modules', TeamModules::cover($session, ExpertTeam::clarifyPack($session), $current->modules()));
        }

        $selected = $current->selectedModuleKeys();

        $pack = ExpertTeam::pack($session, $current);

        if (! $pack->isEmpty() && $selected !== []) {
            return $this->generateByModule($session, $current, $pack);
        }

        $session = $this->sessions->beginGeneration($session, Stage::Outline);

        GenericMode::ensureResearch($session, 'outline', $this->answersText($current));
        $ruleTries = 0;

        // 工作台分期：第一期只放核心表单。老向导没有这一步，提示词和结果都不变
        $phase = $session->isStudio() ? OutlinePhase::plan($session, $current, KnowledgePack::empty()) : null;
        $suggested = [];
        // 客户要的张数比模块还少（「只要两张表」）时，不能再要求每个模块都有表单
        $covered = $phase !== null && $phase->limit < count($selected) ? [] : $selected;

        $prompt = $this->prompts->build(Stage::Outline, [
            'session' => $session,
            'intent' => (string) $session->intent_text,
            'domain' => (string) ($current->domain() ?? 'other'),
            'app_name' => $current->appName(),
            'modules_text' => $this->modulesText($current),
            'answers_text' => $this->answersText($current),
        ]);

        try {
            $outcome = $this->runner->run(
                $session,
                Stage::Outline,
                $prompt['system'],
                SessionContextBridge::withMemory($session, $prompt['user'].($phase === null ? '' : self::phaseText($phase))),
                function (array $json) use ($covered, $current, $session, &$ruleTries, &$suggested): array {
                    $suggested = array_values(array_filter(is_array($json['later'] ?? null) ? $json['later'] : [], 'is_array'));
                    // 契约 17 · A7：目录上的命名 / 禁用词规则，第一次不合规回灌修一次（AG2）
                    $outcome = $this->interpret($json, $covered);
                    if (! is_array($outcome['value']) || ! $outcome['validation']->passed()) {
                        return $outcome;
                    }
                    $violations = \App\Domain\Rules\RuleChecker::checkOutline(
                        app(\App\Domain\Rules\RuleService::class)->effective((int) $session->company_id),
                        (string) ($outcome['value']['app']['name'] ?? $current->appName()),
                        (array) $outcome['value']['columns'],
                    );
                    if ($violations !== []) {
                        $ruleTries++;
                        foreach ($violations as $v) {
                            $message = '不符合生成规则「'.$v['rule_title'].'」：'.$v['message'];
                            $outcome['validation']->add($ruleTries === 1
                                ? \App\Domain\Generation\Contract\ValidationIssue::error('rule.violated', $message, 'columns', '按这条生成规则改名，其余不变。')
                                : \App\Domain\Generation\Contract\ValidationIssue::warning('rule.violated', $message, 'columns'));
                        }
                    }

                    return $outcome;
                },
                // 有回合在跑时：thinking 与目录 JSON 都逐字直播
                $prompt['options'] + ['json_key' => 'outline', 'json_label' => $current->appName()],
            );
        } catch (GenerationFailedException $e) {
            $this->sessions->failGeneration($session, $e->getMessage());

            throw $e;
        }

        // 重新生成会换掉整棵树，挂在旧 key 上的表单字段全部失效
        $blueprint = $this->blueprints->latest($session)
            ->withMerge($outcome['value'])
            ->with('forms', [])
            ->with('outline_notes', $outcome['validation']->toArray()['issues']);

        if ($phase !== null) {
            $settled = $phase->settle($blueprint->columns(), array_slice($suggested, 0, 30));
            $blueprint = $blueprint->with('columns', $settled['columns'])->with('later', $settled['later']);
        }

        return $this->sessions->completeGeneration($session, Stage::Outline, $blueprint, $session->user_id);
    }

    /**
     * 有专家时：一个模块一次调用，并发跑完再拼成一棵树。
     *
     * 关键不在快，在深。让模型一次铺完二十个模块，它会自己给自己省事 ——
     * 每个模块收敛成一张表，看着像一套系统，用起来什么都记不下。一次只给它
     * 一个模块，注意力集中在这一块上，「安全生产责任制」才会自然展开成
     * 责任书、考核记录、履职台账几张表。
     *
     * @throws GenerationFailedException
     */
    private function generateByModule(AiGenSession $session, Blueprint $current, KnowledgePack $pack): AiGenBlueprint
    {
        $phase = OutlinePhase::plan($session, $current, $pack);
        $current = $current->with('modules', $phase->modules());
        $targets = $this->moduleTargets($current, $phase);
        $team = ExpertTeam::hasMembers($session);

        if ($targets === []) {
            throw StageConflictException::nothingToGenerate(Stage::Outline);
        }

        $session = $this->sessions->beginGeneration($session, Stage::Outline);

        GenericMode::ensureResearch($session, 'outline', $this->answersText($current));

        $answers = $this->answersText($current);
        // 每个模块由它自己的专家来铺；没有子专家时就都是主专家
        $experts = [];

        foreach ($targets as $key => $target) {
            $experts[$key] = ExpertTeam::forModule($session, (string) $key, $current);
            $targets[$key]['expert_id'] = $experts[$key]['expert_id'] ?? null;
        }

        $order = array_keys($targets);

        if ($team) {
            $targets = TeamOutline::interleave($targets, static fn (string $key): ?int => $targets[$key]['expert_id']);
        }

        $pool = null;

        try {
            $requests = [];

            foreach ($targets as $key => $target) {
                $prompt = $this->prompts->build(Stage::Outline, [
                    'session' => $session,
                    'variant' => 'module',
                    'persona' => $experts[$key]['persona'] ?? null,
                    'intent' => (string) $session->intent_text,
                    'app_name' => $current->appName(),
                    'module_key' => $key,
                    'module_name' => $target['name'],
                    'module_purpose' => $target['purpose'],
                    'baseline_text' => $target['baseline'],
                    'form_limit' => $target['limit'],
                    'total_limit' => $phase->counted() ? $phase->limit : null,
                    'sibling_modules_text' => $team
                        ? TeamOutline::siblingsText($targets, (string) $key, $pack)
                        : $this->siblingModulesText($targets, $key),
                    'answers_text' => $answers,
                ]);

                $requests[$key] = [
                    'system' => $prompt['system'],
                    'user' => SessionContextBridge::withMemory($session, $prompt['user']),
                    'options' => $prompt['options'],
                ];
            }

            $pool = AgentPool::start($session, array_map(
                static fn (array $t): array => ['expert_id' => $t['expert_id'], 'scope' => $t['name']],
                $targets,
            ));

            $batch = $this->runner->runBatch(
                $session,
                Stage::Outline,
                $requests,
                fn (string $key, array $json): array => $this->interpretModule($key, $json),
                [
                    // 有回合在跑时一模块一条流并行直播：thinking 按模块分组，JSON 逐字打印
                    'stream' => true,
                    'json_key' => true,
                    'on_item' => static fn (string $key) => $pool->settled($key),
                    'labels' => array_map(static fn (array $t): string => $t['name'], $targets),
                ],
            );
        } catch (StageConflictException $e) {
            $this->sessions->failGeneration($session, $e->getMessage());

            throw $e;
        } finally {
            $pool?->finish();
        }

        $byModule = [];
        $failures = [];
        $filled = [];

        foreach ($team ? $order : array_keys($batch['results']) as $key) {
            $result = $batch['results'][$key] ?? null;

            if (is_array($result)) {
                $byModule[$key] = $result['value'];

                continue;
            }

            $failures[$key] = $result instanceof GenerationFailedException ? $result->getMessage() : '没有收到结果';
        }

        // 多专家时，有一位没做出来不能让他那一块整个消失：用他的蓝本清单先顶上
        if ($team && $byModule !== []) {
            foreach ($failures as $key => $message) {
                $columns = TeamOutline::fromPack($phase->forms((string) $key), (string) $key, $targets[$key]['name']);

                if ($columns !== []) {
                    $byModule[$key] = $columns;
                    $filled[$key] = $targets[$key]['name'];
                    unset($failures[$key]);
                }
            }

            // 补进来的放回它原来的位置，目录顺序和客户勾选的顺序一致
            $byModule = array_replace(array_intersect_key(array_flip($order), $byModule), $byModule);
        }

        $sharedForms = null;

        if ($team && $byModule !== []) {
            $merge = TeamOutline::merge($session, $current, $pack, $byModule);
            $merged = $merge['columns'];
            $sharedForms = $merge['shared'];
            $current = $this->markMergedModules($current, $merge['merged_modules']);
        } else {
            $merged = $byModule === [] ? [] : array_merge(...array_values($byModule));
        }

        // 一个模块都没铺出来才算阶段失败。铺出来一部分就先给用户看：
        // 少两个模块可以让专家补齐，整棵树没了就只能从头再来
        if ($merged === []) {
            $reason = '所有模块的栏目生成都失败了：'.implode('；', array_slice($failures, 0, 3));
            $this->sessions->failGeneration($session, $reason);

            throw GenerationFailedException::validation(
                Stage::Outline,
                (new ValidationResult)->add(ValidationIssue::error('outline.all_modules_failed', $reason, 'columns')),
                null,
                $batch['usage'],
            );
        }

        $normalized = (new ColumnTreeNormalizer)->normalize(
            $merged,
            // 整个留到以后的模块不算漏
            array_values(array_intersect($current->selectedModuleKeys(), $order)),
            self::SOFT_MAX_COLUMNS_WITH_EXPERT,
        );

        $validation = (new ValidationResult)->addNotes($normalized['notes']);

        foreach ($failures as $key => $message) {
            $validation->add(ValidationIssue::warning(
                'outline.module_failed',
                "模块「{$key}」的栏目没能生成（{$message}），可以在确认前手工补上，或让专家重跑一次。",
                'columns',
            ));
        }

        foreach ($filled as $name) {
            $validation->add(ValidationIssue::warning(
                'outline.module_from_baseline',
                "模块「{$name}」这次没能按你的情况细化，先用了专家的标准表单清单。可以直接在目录里增删，或重新生成一次。",
                'columns',
            ));
        }

        $settled = $phase->settle($normalized['columns']);
        $columns = TeamOutline::tag($session, $current, $settled['columns']);
        $blueprint = $this->blueprints->latest($session)
            ->with('modules', $current->modules())
            ->with('later', $settled['later']);

        if ($sharedForms !== null) {
            $blueprint = $blueprint->with('shared_forms', TeamOutline::sharedForms($sharedForms, $pack, $columns));
        }

        $blueprint = $blueprint
            ->with('columns', $columns)
            ->with('forms', [])
            ->with('outline_notes', $validation->toArray()['issues']);

        return $this->sessions->completeGeneration($session, Stage::Outline, $blueprint, $session->user_id);
    }

    /**
     * 有的模块里的表单全并到别处去了：取消勾选并记下并到了哪，免得留一个空模块。
     *
     * @param  array<string, string>  $merged  模块 key => 并入的模块 key
     */
    private function markMergedModules(Blueprint $blueprint, array $merged): Blueprint
    {
        if ($merged === []) {
            return $blueprint;
        }

        return $blueprint->with('modules', array_map(
            static fn (array $m): array => isset($merged[(string) ($m['key'] ?? '')])
                ? ['selected' => false, 'merged_into' => $merged[(string) $m['key']]] + $m
                : $m,
            $blueprint->modules(),
        ));
    }

    /**
     * 要铺哪些模块，以及每个模块的蓝本。
     *
     * 以用户在澄清阶段勾选的为准，知识包只提供蓝本。勾了但蓝本里没有的照样铺，
     * 只是没有基线表单清单 —— 客户提的行业特例本来就不在蓝本里。
     *
     * 第一期一张都没排上的模块不铺，省下那次调用。
     *
     * @return array<string, array{name: string, purpose: string, baseline: string, form_names: array<int, string>, limit: int}>
     */
    private function moduleTargets(Blueprint $current, OutlinePhase $phase): array
    {
        $selected = array_flip($current->selectedModuleKeys());
        $targets = [];

        foreach ($current->modules() as $module) {
            $key = (string) ($module['key'] ?? '');

            $quota = $phase->quota($key);

            if ($key === '' || ! isset($selected[$key]) || $quota === 0) {
                continue;
            }

            $forms = $phase->forms($key);

            $targets[$key] = [
                'name' => (string) ($module['name'] ?? $key),
                'purpose' => (string) ($module['description'] ?? ''),
                'baseline' => $this->baselineText($forms),
                'form_names' => array_values(array_filter(array_map(static fn (array $f): string => trim((string) ($f['name'] ?? '')), $forms))),
                'limit' => $quota,
            ];
        }

        return $targets;
    }

    /** 通用模式一次铺完整棵树，张数和「以后再加」的写法接在任务后面 */
    private static function phaseText(OutlinePhase $phase): string
    {
        return "\n\n【第一期的范围】\n"
            .($phase->counted()
                ? "客户说了要 {$phase->limit} 张表单，就给 {$phase->limit} 张，具体是哪几张以他的原话为准，其他数量要求以这条为准。"
                : "第一期只放最核心的表单，合计不超过 {$phase->limit} 张：先保证客户原话和附件里点名的，再放别的表单要关联的基础资料，其余按重要程度取舍。")
            ."\n值得做、但这一期没放的，写进顶层的 later 数组（不超过 20 项），不要放进 columns："
            ."\n\"later\": [{ \"module\": \"模块 key\", \"name\": \"表单名\", \"node_type\": \"form\", \"purpose\": \"记录什么\" }]";
    }

    /** @param array<int, array<string, mixed>> $forms */
    private function baselineText(array $forms): string
    {
        $lines = [];

        foreach ($forms as $form) {
            $type = ($form['node_type'] ?? 'form') === 'flow_form' ? 'flow_form（带审批）' : 'form';
            $purpose = trim((string) ($form['purpose'] ?? ''));

            $lines[] = sprintf(
                '- %s（%s）%s',
                $form['name'] ?? $form['key'] ?? '',
                $type,
                $purpose !== '' ? '：'.$purpose : '',
            );
        }

        return implode("\n", $lines);
    }

    /**
     * 别的模块已经有哪些表单。
     *
     * 模块是并发跑的，各自看不见对方的产出，于是「仓库档案」会同时出现在
     * 组织模块和基础资料模块里 —— 两轮调用都觉得自己该管仓库。光给模块名
     * 不够，得把表单名摊开，模型才知道这张表已经有人建了。
     *
     * 自己要排除掉：本模块的清单已经在 baseline_text 里，再出现一次只会让
     * 模型以为那是「别人的表单」而躲开不建。
     *
     * @param  array<string, array{name: string, purpose: string, baseline: string, form_names: array<int, string>}>  $targets
     */
    private function siblingModulesText(array $targets, string $excludeKey): string
    {
        $lines = [];

        foreach ($targets as $key => $target) {
            if ($key === $excludeKey) {
                continue;
            }

            $lines[] = '- '.$target['name'].'（'.$key.'）';

            foreach ($target['form_names'] as $name) {
                $lines[] = '    · '.$name;
            }
        }

        return implode("\n", $lines);
    }

    /**
     * 单个模块的输出。这里不跑 ColumnTreeNormalizer —— 它要看到整棵树才能判断
     * 父子关系、重名与空分组，逐模块跑等于每次都拿着残缺的树下结论。
     *
     * @return array{value: array<int, array>|null, validation: ValidationResult}
     */
    private function interpretModule(string $moduleKey, array $json): array
    {
        $validation = StageContracts::validateShape(Stage::Outline, $json);

        if (! $validation->passed()) {
            return ['value' => null, 'validation' => $validation];
        }

        $columns = [];
        $forms = 0;

        foreach ($json['columns'] as $column) {
            if (! is_array($column)) {
                continue;
            }

            $nodeType = strtolower(trim((string) ($column['node_type'] ?? $column['nodeType'] ?? 'form')));

            if ($nodeType !== ColumnTreeNormalizer::NODE_GROUP) {
                $forms++;
                // 模型偶尔漏填 module，漏了这棵树就过不了覆盖度校验。
                // 这一轮本来就只在铺这个模块，直接补上比回灌一轮便宜
                $column['module'] = $moduleKey;
            }

            $columns[] = $column;
        }

        if ($forms === 0) {
            $validation->add(ValidationIssue::error(
                'outline.module_has_no_form',
                "模块「{$moduleKey}」一张表单都没有。",
                'columns',
                '至少给出一个 node_type=form 或 flow_form 的栏目，并把 module 字段填成 '.$moduleKey.'。',
            ));
        }

        return ['value' => $columns, 'validation' => $validation];
    }

    /**
     * 人工编辑整棵树后提交。
     *
     * 传全量而不是增量：树的编辑往往是「删两个、挪一个、改三个名字」，
     * 增量协议要表达这些反而更容易对不上。
     *
     * @param  array<int, array>  $columns
     *
     * @throws BlueprintValidationException
     * @throws StageConflictException
     */
    public function updateColumns(
        AiGenSession $session,
        array $columns,
        ?string $appName = null,
        bool $confirm = false,
        ?int $userId = null,
    ): AiGenBlueprint {
        if ($session->stage !== Stage::Outline) {
            throw StageConflictException::wrongStage($session->stage, Stage::Outline);
        }

        $current = $this->blueprints->latest($session);

        $normalized = (new ColumnTreeNormalizer)->normalize(
            $columns,
            array_values(array_filter(
                $current->selectedModuleKeys(),
                static fn (string $key): bool => ! OutlinePhase::modulePostponed($current, $key),
            )),
            // 手工编辑时的上限要和生成时一致，否则用户一保存就多出一条「栏目偏多」
            $session->hasExpert() ? self::SOFT_MAX_COLUMNS_WITH_EXPERT : ColumnTreeNormalizer::DEFAULT_SOFT_MAX_COLUMNS,
        );
        $validation = (new ValidationResult)->addNotes($normalized['notes']);

        if (! $validation->passed()) {
            throw BlueprintValidationException::of($validation);
        }

        $blueprint = $current->with('columns', TeamOutline::tag($session, $current, $normalized['columns'], $current->columns()));

        if ($appName !== null) {
            $trimmed = trim($appName);

            if ($trimmed === '') {
                throw BlueprintValidationException::of(
                    (new ValidationResult)->add(ValidationIssue::error('outline.app_name_empty', '应用名不能为空。', 'app.name'))
                );
            }

            $blueprint = $blueprint->with('app.name', mb_substr($trimmed, 0, self::MAX_APP_NAME));
        }

        // 改过树就必须重跑字段：旧 forms 是按旧 key 生成的
        $blueprint = $blueprint
            ->with('forms', [])
            ->with('outline_notes', $validation->toArray()['issues']);

        $record = $this->blueprints->save($session, Stage::Outline, $blueprint, 'human', $userId);

        if ($confirm) {
            $this->sessions->confirmStage($session, $userId);
        }

        return $record;
    }

    // ---------- 模型输出解释 ----------

    /**
     * @param  array<int, string>  $selectedModuleKeys
     * @return array{value: array|null, validation: ValidationResult}
     */
    private function interpret(array $json, array $selectedModuleKeys): array
    {
        $validation = StageContracts::validateShape(Stage::Outline, $json);

        if (! $validation->passed()) {
            return ['value' => null, 'validation' => $validation];
        }

        $normalized = (new ColumnTreeNormalizer)->normalize($json['columns'], $selectedModuleKeys);
        $validation->addNotes($normalized['notes']);

        $appName = trim((string) data_get($json, 'app.name', ''));

        $value = ['columns' => $normalized['columns']];

        // 模型这一轮可能给出更贴切的应用名；给了就用，没给就保留澄清阶段的
        if ($appName !== '') {
            $value['app'] = ['name' => mb_substr($appName, 0, self::MAX_APP_NAME)];
        }

        return ['value' => $value, 'validation' => $validation];
    }

    // ---------- 提示词上下文 ----------

    private function modulesText(Blueprint $blueprint): string
    {
        $selected = array_flip($blueprint->selectedModuleKeys());
        $lines = [];

        foreach ($blueprint->modules() as $module) {
            $key = (string) ($module['key'] ?? '');

            if (! isset($selected[$key])) {
                continue;
            }

            $line = '- '.$key.'：'.(string) ($module['name'] ?? '');

            $description = trim((string) ($module['description'] ?? ''));
            if ($description !== '') {
                $line .= '（'.$description.'）';
            }

            $tags = [];
            if ($module['needsApproval'] ?? false) {
                $tags[] = '需要审批';
            }
            if ($module['needsPrint'] ?? false) {
                $tags[] = '需要打印';
            }
            if ($tags !== []) {
                $line .= ' ['.implode('，', $tags).']';
            }

            $lines[] = $line;
        }

        return implode("\n", $lines);
    }

    private function answersText(Blueprint $blueprint): string
    {
        $lines = [];

        foreach (ClarifyService::answerDigest($blueprint) as $item) {
            $lines[] = '- '.$item['question'].' → '.implode('、', $item['answer']);
        }

        return implode("\n", $lines);
    }
}
