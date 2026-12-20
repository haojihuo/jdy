<?php

namespace App\Domain\Generation\Stages;

use App\Domain\Expert\AgentPool;
use App\Domain\Expert\AnswerLimits;
use App\Domain\Expert\ExpertTeam;
use App\Domain\Expert\FormConcept;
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
use App\Domain\Requirements\ScopeLimits;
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

    /** 裁剪后少于这么多张（且裁前至少两倍）就算裁过头了，退回推荐清单 */
    private const MIN_KEPT_FORMS = 3;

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
    /**
     * @param  string|null  $size  客户在目录确认卡上选的规模档（lite / standard / full）；null = 按原话定
     */
    public function generate(AiGenSession $session, ?string $size = null): AiGenBlueprint
    {
        $this->sessions->assertStageReady($session, Stage::Outline);

        $current = $this->blueprints->latest($session);

        if (ExpertTeam::hasMembers($session)) {
            $current = $current->with('modules', TeamModules::cover($session, ExpertTeam::clarifyPack($session), $current->modules()));
        }

        $selected = $current->selectedModuleKeys();

        $pack = ExpertTeam::pack($session, $current);
        // 工作台按规模档建（product/45）。老向导没有这一步，提示词和结果都不变
        $scale = $session->isStudio() ? $this->scaleFor($session, $current, $pack, $size) : null;

        if ($selected !== [] && (! $pack->isEmpty() || ($scale !== null && $scale['phase']->needsModuleCalls()))) {
            // 没有专家资料、又要按体系建 40 张以上时，也一个模块一次调用：一次铺完整棵树会被截断（S7）
            return $this->generateByModule($session, $current, $pack, $scale);
        }

        $session = $this->sessions->beginGeneration($session, Stage::Outline);

        GenericMode::ensureResearch($session, 'outline', $this->answersText($current));
        $ruleTries = 0;

        $phase = $scale['phase'] ?? null;
        $suggested = [];
        // 客户要的张数比模块还少（「只要两张表」）时，不能再要求每个模块都有表单
        $covered = $phase !== null && $phase->limit < count($selected) ? [] : $selected;
        // 客户说了不要 / 别单开的模块，不能再逼模型给它建表（outline.module_not_covered，狠测 P5「返修登记」）
        $scope = ScopeLimits::of($session);
        $covered = $this->withinScope($scope, $current, $covered);

        $prompt = $this->prompts->build(Stage::Outline, [
            'session' => $session,
            'intent' => (string) $session->intent_text,
            'domain' => (string) ($current->domain() ?? 'other'),
            'app_name' => $current->appName(),
            'modules_text' => $this->modulesText($current),
            'answers_text' => $this->answersText($current),
            'scale' => $phase?->exact() ? null : $phase?->size,
        ]);

        try {
            $outcome = $this->runner->run(
                $session,
                Stage::Outline,
                $prompt['system'],
                SessionContextBridge::withMemory($session, $prompt['user'].($phase === null ? '' : self::phaseText($phase)).self::scopeText($scope)),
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
        $untrimmed = $blueprint->columns();

        if ($phase !== null) {
            $settled = $phase->settle($blueprint->columns(), array_slice($suggested, 0, 30));
            $blueprint = $blueprint->with('columns', $settled['columns'])->with('later', $settled['later']);
            $blueprint = $blueprint->with('outline_scale', $this->scaleRecord($session, $scale, $blueprint, KnowledgePack::empty()));
        }

        [$blueprint, $dropped] = $this->holdScope($scope, $blueprint, (string) $session->intent_text);
        $blueprint = $this->keepSome($session, $blueprint, $untrimmed, $phase, $dropped);

        return $this->told($session, $this->sessions->completeGeneration($session, Stage::Outline, $blueprint, $session->user_id), $dropped);
    }

    /**
     * 这一次按哪一档建（product/45 S1、S6）。
     *
     * 客户在确认卡上选过的（这次传进来的，或上一次记在蓝图里的）照选的来；没选过时按原话定，
     * 标准 / 完整档本月剩余点数不够时先按精简规划，并记下原因告诉他 —— 不是悄悄缩水。
     *
     * @return array{phase: OutlinePhase, chosen: string|null, reason: string}
     */
    private function scaleFor(AiGenSession $session, Blueprint $current, KnowledgePack $pack, ?string $size): array
    {
        $chosen = in_array($size, OutlinePhase::SIZES, true) ? $size : OutlinePhase::chosenSize($current);
        $phase = OutlinePhase::plan($session, $current, $pack, null, $chosen);
        $reason = '';

        if ($chosen === null && $phase->broad()) {
            $estimate = app(\App\Billing\GenerationEstimate::class);
            $points = $estimate->pointsFor($phase->limit, $session);
            $remaining = $estimate->remaining((int) $session->company_id);

            if ($remaining !== null && $remaining < $points) {
                $reason = sprintf('本月还剩 %d 点，按完整体系建（约 %d 张、%d 点）不够，先按精简版规划', (int) floor($remaining), $phase->limit, $points);
                $phase = OutlinePhase::plan($session, $current, $pack, null, 'lite');
            }
        }

        return ['phase' => $phase, 'chosen' => $chosen, 'reason' => $reason];
    }

    /**
     * 记在蓝图上的规模：确认卡据此显示三档、默认选中哪一档、为什么。
     *
     * @param  array{phase: OutlinePhase, chosen: string|null, reason: string}  $scale
     * @return array<string, mixed>
     */
    private function scaleRecord(AiGenSession $session, array $scale, Blueprint $blueprint, KnowledgePack $pack): array
    {
        $lead = ExpertTeam::lead($session);
        $industry = trim((string) preg_replace('/(?:经营)?(?:管理)?专家$/u', '', trim((string) ($lead['name'] ?? ''))));

        return [
            'size' => $scale['phase']->exact() ? 'counted' : $scale['phase']->size,
            'chosen' => $scale['chosen'],
            'reason' => $scale['reason'] !== '' ? $scale['reason'] : ($scale['phase']->keptSmall() ? $scale['phase']->smallReason() : ''),
            'industry' => $industry !== '' && preg_match('/^[\x{4e00}-\x{9fa5}A-Za-z]{2,12}$/u', $industry) === 1 ? $industry : '',
            'pages' => \App\Billing\GenerationEstimate::pagesFor($blueprint, $pack)['pages'],
            // 狠测 K2 / P1：按原话少建了哪几类、哪些天天填的单子没挂审批
            'note' => $scale['phase']->note(),
        ];
    }

    /** @param array<int, string> $keys */
    private function withinScope(ScopeLimits $scope, Blueprint $current, array $keys): array
    {
        if ($scope->isEmpty()) {
            return $keys;
        }

        $names = [];
        foreach ($current->modules() as $m) {
            $names[(string) ($m['key'] ?? '')] = (string) ($m['name'] ?? '');
        }

        return array_values(array_filter($keys, static fn (string $k): bool => $scope->refuses($names[$k] ?? '') === null));
    }

    private static function scopeText(ScopeLimits $scope): string
    {
        $text = $scope->promptText();

        return $text === '' ? '' : "\n\n".$text."\n目录里不要出现客户说了不要的表；说了「别另开」的内容并进原来那张单，不单独建表；说了只要哪几样，就只围绕这几样建（它们要用到的基础资料可以有）。";
    }

    /**
     * 硬约束：客户说不要的、别单开的、和他点的那几样不沾边的表单，模型给了也裁掉；裁了什么写进目录备注。
     *
     * @return array{0: Blueprint, 1: list<array{name: string, why: string}>}
     */
    private function holdScope(ScopeLimits $scope, Blueprint $blueprint, string $intent = ''): array
    {
        $trimmed = $scope->trimColumns($blueprint->columns());

        // W3（大系统验证问题 3）：追问卡上没选的那几类（盲板抽堵、构成重大危险源……）也是硬约束，模型给了也裁掉
        $answered = AnswerLimits::of($blueprint, $intent)->trimColumns($trimmed['columns'], static fn (string $name): bool => $scope->wanted($name));
        $trimmed = ['columns' => $answered['columns'], 'dropped' => [...$trimmed['dropped'], ...$answered['dropped']]];

        if ($trimmed['dropped'] === []) {
            return [$blueprint, []];
        }

        $notes = is_array($blueprint->get('outline_notes')) ? $blueprint->get('outline_notes') : [];
        $notes[] = ValidationIssue::warning('outline.scope_trimmed', ScopeLimits::droppedText($trimmed['dropped']), 'columns')->toArray();

        return [$blueprint->with('columns', $trimmed['columns'])->with('outline_notes', $notes)->with('scope_trimmed', $trimmed['dropped']), $trimmed['dropped']];
    }

    /**
     * 不管哪条裁剪规则（原话只建哪几样、追问卡没选的、说了不要的、规模档），都不能把目录裁空或裁得只剩一两张（会话 63）：
     * 退回裁之前的推荐清单，并在回复里说明。退回后还是一张表单都没有 —— 不出「确认目录」卡，记失败让他重试。
     *
     * @param  array<int, array<string, mixed>>  $untrimmed  按规模档、按原话裁之前的目录
     * @param  list<array{name: string, why: string}>  $dropped
     */
    private function keepSome(AiGenSession $session, Blueprint $blueprint, array $untrimmed, ?OutlinePhase $phase, array &$dropped): Blueprint
    {
        $forms = static fn (array $columns): int => count(array_filter($columns, static fn (mixed $c): bool => is_array($c) && in_array((string) ($c['node_type'] ?? ''), ['form', 'flow_form'], true)));
        $kept = $forms($blueprint->columns());
        $before = $forms($untrimmed);
        $tooFew = $kept === 0 || ($phase !== null && ! $phase->counted() && $kept < self::MIN_KEPT_FORMS && $before >= self::MIN_KEPT_FORMS * 2);

        if ($tooFew && $before > $kept) {
            $text = $kept === 0
                ? sprintf('按您说的范围裁完一张表单都不剩了，先按推荐的 %d 张给您；不要的直接在目录里删，或者跟我说「只要…」。', $before)
                : sprintf('按您说的范围裁完只剩 %d 张表单，太少了用不起来，先按推荐的 %d 张给您；不要的直接在目录里删，或者跟我说「只要…」。', $kept, $before);
            $notes = is_array($blueprint->get('outline_notes')) ? $blueprint->get('outline_notes') : [];
            $notes[] = ValidationIssue::warning('outline.trim_reverted', $text, 'columns')->toArray();
            $blueprint = $blueprint->with('columns', $untrimmed)->with('outline_notes', $notes)->with('scope_trimmed', []);
            $scale = $blueprint->get('outline_scale');

            if (is_array($scale)) {
                $scale['note'] = $text;
                $blueprint = $blueprint->with('outline_scale', $scale);
            }

            \Illuminate\Support\Facades\Log::warning('ai.outline.trim_reverted', ['session_id' => $session->id, 'kept' => $kept, 'before' => $before]);
            $dropped = [];
            // 没有规模记录（老向导）时，说明单独记一条消息
            if (! is_array($scale)) {
                $this->sessions->recordMessage($session->refresh(), Stage::Outline, 'system', $text);
            }
        }

        if ($forms($blueprint->columns()) === 0) {
            $reason = '目录没有规划出任何表单，请点「重新规划目录」再试一次。';
            $this->sessions->failGeneration($session, $reason);

            throw GenerationFailedException::validation(
                Stage::Outline,
                (new ValidationResult)->add(ValidationIssue::error('outline.empty', $reason, 'columns')),
            );
        }

        return $blueprint;
    }

    /** 裁了东西要跟客户说一声，不能悄悄少几张 */
    private function told(AiGenSession $session, AiGenBlueprint $record, array $dropped): AiGenBlueprint
    {
        if ($dropped !== []) {
            $this->sessions->recordMessage($session->refresh(), Stage::Outline, 'system', ScopeLimits::droppedText($dropped));
        }

        return $record;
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
    private function generateByModule(AiGenSession $session, Blueprint $current, KnowledgePack $pack, ?array $scale = null): AiGenBlueprint
    {
        $phase = $scale['phase'] ?? OutlinePhase::plan($session, $current, $pack);
        $current = $current->with('modules', $phase->modules());
        $targets = $this->moduleTargets($current, $phase);
        $team = ExpertTeam::hasMembers($session);
        // 客户说了不要 / 别单开的模块：不铺，省下那次调用（狠测 P5）
        $scope = ScopeLimits::of($session);
        $targets = array_intersect_key($targets, array_flip($this->withinScope($scope, $current, array_map('strval', array_keys($targets)))));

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
                    'broad' => $phase->broad(),
                    'bound' => $phase->bound(),
                    'sibling_modules_text' => $team
                        ? TeamOutline::siblingsText($targets, (string) $key, $pack)
                        : $this->siblingModulesText($targets, $key),
                    'answers_text' => $answers,
                ]);

                $requests[$key] = [
                    'system' => $prompt['system'],
                    'user' => SessionContextBridge::withMemory($session, $prompt['user'].self::scopeText($scope)),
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
            // 复测 F6：两个模块各建了一张同一件事的表（「留样销毁登记」和「留样销毁记录」），留先出现的那张
            [$byModule, $twins] = self::dropCrossModuleTwins($byModule);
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
            $current->selectedModuleKeys(),
        );

        $validation = (new ValidationResult)->addNotes($normalized['notes']);

        // 通用模式原来一次铺完整棵树时会核对命名 / 禁用词规则；按模块铺时在这里核对一遍，只提醒（A7）
        if ($pack->isEmpty()) {
            foreach (\App\Domain\Rules\RuleChecker::checkOutline(
                app(\App\Domain\Rules\RuleService::class)->effective((int) $session->company_id),
                $current->appName(),
                $normalized['columns'],
            ) as $v) {
                $validation->add(ValidationIssue::warning('rule.violated', '不符合生成规则「'.$v['rule_title'].'」：'.$v['message'], 'columns'));
            }
        }

        foreach ($twins ?? [] as [$kept, $gone]) {
            $validation->add(ValidationIssue::warning('outline.duplicate_dropped', "「{$gone}」和「{$kept}」是同一件事，两个模块各建了一张，只留了「{$kept}」。", 'columns'));
        }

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

        $untrimmed = TeamOutline::tag($session, $current, $normalized['columns']);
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

        if ($scale !== null) {
            $blueprint = $blueprint->with('outline_scale', $this->scaleRecord($session, $scale, $blueprint, $pack));
        }

        [$blueprint, $dropped] = $this->holdScope($scope, $blueprint, (string) $session->intent_text);
        $blueprint = $this->keepSome($session, $blueprint, $untrimmed, $phase, $dropped);

        return $this->told($session, $this->sessions->completeGeneration($session, Stage::Outline, $blueprint, $session->user_id), $dropped);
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
            .match (true) {
                $phase->counted() => "客户说了要 {$phase->limit} 张表单，就给 {$phase->limit} 张，具体是哪几张以他的原话为准，其他数量要求以这条为准。",
                $phase->broad() => "按这个行业的完整体系建，合计 {$phase->limit} 张左右：先保证客户原话和附件里点名的，再按业务拆细，不要收着做。",
                default => "第一期只放最核心的表单，合计不超过 {$phase->limit} 张：先保证客户原话和附件里点名的，再放别的表单要关联的基础资料，其余按重要程度取舍。",
            }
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
        // 复测 F5 · G5：删掉过又加回来的表单，模块按删之前的认回来（不然模块勾不回去、表单落进「补充表单」）
        $columns = self::rebindReadded($current, $columns);
        // F5（HK5 H1）：一个模块的表单在目录里删光了，就是不要这个模块了 —— 同步取消勾选，不能再拦着报「模块没有表单」；
        // 后来又把它的表单加回来，再勾上
        $current = self::syncModuleSelection($current, $columns);
        // 复测 F23（HK23 · G-2）：只拦这次编辑新造成的空模块。改之前就没有表的模块（目录初版漏了）不能拿来拒绝「把 X 和 Y 加上」——
        // 以前提示「这些模块一张单据都没有了」把客户带偏，其实不是这句话造成的
        $coveredBefore = [];
        foreach ($current->columns() as $c) {
            if (is_array($c) && ($c['node_type'] ?? '') !== ColumnTreeNormalizer::NODE_GROUP && is_string($c['module'] ?? null) && $c['module'] !== '') {
                $coveredBefore[$c['module']] = true;
            }
        }

        $normalized = (new ColumnTreeNormalizer)->normalize(
            $columns,
            array_values(array_filter(
                $current->selectedModuleKeys(),
                static fn (string $key): bool => ! OutlinePhase::modulePostponed($current, $key) && isset($coveredBefore[$key]),
            )),
            // 手工编辑时的上限要和生成时一致，否则用户一保存就多出一条「栏目偏多」
            $session->hasExpert() ? self::SOFT_MAX_COLUMNS_WITH_EXPERT : ColumnTreeNormalizer::DEFAULT_SOFT_MAX_COLUMNS,
            // F4（HK4 N7）：部分表留到以后的模块仍是勾选的，不能报「引用了未勾选的模块」
            $current->selectedModuleKeys(),
            // F5（HK5 H1）：这条路的提示是给用户看的，模块用中文名，不露 key
            self::moduleNames($current),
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

    /**
     * F5（HK5 H1）：改目录前后对比每个模块还有没有表单。原来有、现在一张都没了 → 取消勾选（记 dropped_in_outline）；
     * 因为这个原因取消的、现在又有表单了 → 重新勾上。合并掉的模块（merged_into）不动。
     *
     * @param  array<int, mixed>  $columns
     */
    public static function syncModuleSelection(Blueprint $current, array $columns): Blueprint
    {
        $before = self::coveredModules($current->columns());
        $now = self::coveredModules($columns);
        $modules = array_values($current->modules());
        $changed = false;

        foreach ($modules as $i => $module) {
            if (! is_array($module) || ! is_string($module['key'] ?? null) || $module['key'] === '') {
                continue;
            }
            $key = $module['key'];
            $selected = (bool) ($module['selected'] ?? true);

            if ($selected && isset($before[$key]) && ! isset($now[$key])) {
                $modules[$i]['selected'] = false;
                $modules[$i]['dropped_in_outline'] = true;
                $changed = true;
            } elseif (! $selected && ($module['dropped_in_outline'] ?? false) && isset($now[$key])) {
                $modules[$i]['selected'] = true;
                unset($modules[$i]['dropped_in_outline']);
                $changed = true;
            }
        }

        $out = $changed ? $current->with('modules', $modules) : $current;
        $removed = self::removedRecord($current, $columns);

        return $removed === (array) $current->get('outline_removed', []) ? $out : $out->with('outline_removed', $removed);
    }

    /**
     * 复测 F5 · G5：目录阶段删掉的表单记下来（名字、原 key、模块、原分组），加回来时照原样认回去；加回来了就从记录里拿掉。
     *
     * @return list<array{key: string, name: string, node_type: string, module: string, group_key: string, group_name: string, purpose: string}>
     */
    public static function removedRecord(Blueprint $current, array $columns): array
    {
        $record = array_values(array_filter((array) $current->get('outline_removed', []), 'is_array'));
        $nowNames = [];
        $nowKeys = [];
        foreach ($columns as $c) {
            if (is_array($c)) {
                $nowNames[FormConcept::fold((string) ($c['name'] ?? ''))] = true;
                $nowKeys[(string) ($c['key'] ?? '')] = true;
            }
        }
        $groups = [];
        foreach ($current->columns() as $c) {
            if (($c['node_type'] ?? '') === 'group') {
                $groups[(string) $c['key']] = (string) ($c['name'] ?? '');
            }
        }
        foreach ($current->formColumns() as $c) {
            $key = (string) ($c['key'] ?? '');
            if ($key === '' || isset($nowKeys[$key]) || isset($nowNames[FormConcept::fold((string) ($c['name'] ?? ''))])) {
                continue;
            }
            $record = array_values(array_filter($record, static fn (array $r): bool => FormConcept::fold((string) $r['name']) !== FormConcept::fold((string) ($c['name'] ?? ''))));
            $record[] = [
                'key' => $key,
                'name' => (string) ($c['name'] ?? ''),
                'node_type' => (string) ($c['node_type'] ?? 'form'),
                'module' => is_string($c['module'] ?? null) ? $c['module'] : '',
                'group_key' => (string) ($c['parent_key'] ?? ''),
                'group_name' => $groups[(string) ($c['parent_key'] ?? '')] ?? '',
                'purpose' => mb_substr((string) ($c['purpose'] ?? ''), 0, 200),
            ];
        }

        // 加回来了的不再记
        $record = array_values(array_filter($record, static fn (array $r): bool => ! isset($nowNames[FormConcept::fold((string) $r['name'])])));

        return array_slice($record, -40);
    }

    /**
     * 复测 F5 · G5：这次新出现、没挂模块、名字和删掉过的表单一样的栏目，模块按删之前的认回来（模型路径加回来时 module=null）。
     *
     * @param  array<int, mixed>  $columns
     * @return array<int, mixed>
     */
    public static function rebindReadded(Blueprint $current, array $columns): array
    {
        $removed = [];
        $groupOf = [];
        foreach ((array) $current->get('outline_removed', []) as $r) {
            if (is_array($r) && ($r['module'] ?? '') !== '') {
                $removed[FormConcept::fold((string) $r['name'])] = (string) $r['module'];
            }
            if (is_array($r) && ($r['group_key'] ?? '') !== '') {
                $groupOf[FormConcept::fold((string) $r['name'])] = [(string) $r['group_key'], (string) ($r['group_name'] ?? '')];
            }
        }
        if ($removed === [] && $groupOf === []) {
            return $columns;
        }
        $had = array_flip(array_map(static fn (array $c): string => (string) ($c['key'] ?? ''), $current->columns()));
        $groups = [];
        foreach ($columns as $c) {
            if (is_array($c) && in_array(strtolower((string) ($c['node_type'] ?? 'form')), ['group', 'folder', 'category', 'directory', 'dir', 'menu'], true)) {
                $groups[(string) ($c['key'] ?? '')] = true;
            }
        }

        foreach ($columns as $i => $c) {
            if (! is_array($c) || in_array(strtolower((string) ($c['node_type'] ?? 'form')), ['group', 'folder', 'category', 'directory', 'dir', 'menu', 'module'], true)) {
                continue;
            }
            $fold = FormConcept::fold((string) ($c['name'] ?? ''));
            if (isset($had[(string) ($c['key'] ?? '')])) {
                continue;
            }
            $module = $removed[$fold] ?? null;
            if ($module !== null && ! (is_string($c['module'] ?? null) && $c['module'] !== '')) {
                $columns[$i]['module'] = $module;
            }
            // 复测 F6 · G5：「放回去」就是回原来的分组（原分组还在的话），不是模型随手挑的一个
            [$group, $groupName] = $groupOf[$fold] ?? [null, ''];
            if ($group !== null && ! isset($groups[$group]) && $groupName !== '') {
                // 原分组删空时一起去掉了：照原名建回来
                $columns[] = ['key' => $group, 'name' => $groupName, 'node_type' => 'group', 'parent_key' => null];
                $groups[$group] = true;
            }
            if ($group !== null && isset($groups[$group])) {
                $columns[$i]['parent_key'] = $group;
            }
        }

        return $columns;
    }

    /** 去掉「登记 / 记录 / 单 / 表 / 台账」这类说法后缀，剩下的是这张表管的事 */
    public static function twinKey(string $name): string
    {
        $base = FormConcept::fold($name);
        $base = (string) preg_replace('/(登记表|记录表|登记簿|登记单|登记|记录单|记录|台账|台帐|单据|单|表)$/u', '', $base);

        return mb_strlen($base) >= 3 ? $base : FormConcept::fold($name);
    }

    /**
     * 不同模块各出了一张管同一件事的表单：后出现的去掉（同一个模块里的不动，那是模型有意分开的）。
     *
     * @param  array<string, list<array<string, mixed>>>  $byModule
     * @return array{0: array<string, list<array<string, mixed>>>, 1: list<array{0: string, 1: string}>}
     */
    public static function dropCrossModuleTwins(array $byModule): array
    {
        $seen = [];
        $twins = [];
        $isGroup = static fn (array $c): bool => in_array(strtolower((string) ($c['node_type'] ?? 'form')), ['group', 'folder', 'category', 'directory', 'dir', 'menu', 'module', 'dashboard', 'aggregate'], true);

        // F8（复测 F7 · 会话 69）：同一模块里「X台账」和「X登记单 / X登记表 / X登记 / X记录」并存时是一回事 ——
        // 登记单的列表就是台账，去掉台账、留登记单（带审批的那张）。「留样存放位置台账」这种名字主体不同的不动
        foreach ($byModule as $module => $columns) {
            $register = [];
            foreach ($columns as $c) {
                if (is_array($c) && ! $isGroup($c) && preg_match('/^(.{2,})(?:登记单|登记表|登记簿|登记|记录单|记录表|记录)$/u', FormConcept::fold((string) ($c['name'] ?? '')), $m) === 1) {
                    $register[$m[1]] ??= (string) ($c['name'] ?? '');
                }
            }
            foreach ($columns as $i => $c) {
                if (! is_array($c) || $isGroup($c) || preg_match('/^(.{2,})(?:台账|台帐)$/u', FormConcept::fold((string) ($c['name'] ?? '')), $m) !== 1) {
                    continue;
                }
                $left = count(array_filter($byModule[$module], static fn ($x): bool => is_array($x) && ! $isGroup($x)));
                if (isset($register[$m[1]]) && $left > 1) {
                    $twins[] = [$register[$m[1]], (string) ($c['name'] ?? '')];
                    unset($byModule[$module][$i]);
                }
            }
            $byModule[$module] = array_values($byModule[$module]);
        }

        foreach ($byModule as $module => $columns) {
            $mine = [];
            foreach ($columns as $i => $c) {
                if (! is_array($c) || $isGroup($c)) {
                    continue;
                }
                $k = self::twinKey((string) ($c['name'] ?? ''));
                if ($k === '') {
                    continue;
                }
                // 这个模块只剩这一张就不去（模块会变空，确认时报「模块没有表单」）
                $left = count(array_filter($byModule[$module], static fn ($x): bool => is_array($x) && ! $isGroup($x)));
                if (isset($seen[$k]) && $seen[$k][0] !== $module && $left > 1) {
                    $twins[] = [$seen[$k][1], (string) ($c['name'] ?? '')];
                    unset($byModule[$module][$i]);

                    continue;
                }
                $mine[$k] = [$module, (string) ($c['name'] ?? '')];
            }
            $seen += $mine;
            $byModule[$module] = array_values($byModule[$module]);
        }

        return [$byModule, $twins];
    }

    /**
     * 复测 F6：对话里删表后，下面一张表单都不剩的分组一起去掉（手工改目录走 ColumnTreeNormalizer 早就这么做；对话直改漏了，
     * 会话 68 删完留下四个空分组）。只删分组，不动表单、看板、聚合页。
     *
     * @param  array<int, mixed>  $columns
     * @return array<int, mixed>
     */
    public static function dropEmptyGroups(array $columns): array
    {
        $isGroup = static fn ($c): bool => is_array($c) && in_array(strtolower((string) ($c['node_type'] ?? 'form')), ['group', 'folder', 'category', 'directory', 'dir', 'menu'], true);
        do {
            $parent = [];
            foreach ($columns as $c) {
                if (is_array($c)) {
                    $parent[(string) ($c['key'] ?? '')] = (string) ($c['parent_key'] ?? '');
                }
            }
            $used = [];
            foreach ($columns as $c) {
                if (! is_array($c) || $isGroup($c)) {
                    continue;
                }
                $cursor = (string) ($c['parent_key'] ?? '');
                $guard = 0;
                while ($cursor !== '' && $guard++ < 20) {
                    $used[$cursor] = true;
                    $cursor = $parent[$cursor] ?? '';
                }
            }
            $before = count($columns);
            $columns = array_values(array_filter($columns, static fn ($c): bool => ! $isGroup($c) || isset($used[(string) ($c['key'] ?? '')])));
        } while (count($columns) !== $before);

        return $columns;
    }

    /** @return array<string, true> 有表单（非分组）挂着的模块 key */
    private static function coveredModules(array $columns): array
    {
        $covered = [];

        foreach ($columns as $column) {
            if (! is_array($column)) {
                continue;
            }
            $type = strtolower((string) ($column['node_type'] ?? $column['type'] ?? 'form'));
            if (in_array($type, ['group', 'folder', 'category', 'directory', 'dir', 'menu', 'module'], true)) {
                continue;
            }
            $module = $column['module'] ?? null;
            if (is_string($module) && $module !== '') {
                $covered[$module] = true;
            }
        }

        return $covered;
    }

    /** @return array<string, string> 模块 key => 中文名 */
    private static function moduleNames(Blueprint $blueprint): array
    {
        $names = [];

        foreach ($blueprint->modules() as $module) {
            $key = $module['key'] ?? null;
            $name = trim((string) ($module['name'] ?? ''));
            if (is_string($key) && $key !== '' && $name !== '') {
                $names[$key] = $name;
            }
        }

        return $names;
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

        // W3：没选的也说清楚，模型才不会照蓝本把它们建回来
        $limits = AnswerLimits::of($blueprint)->promptText();
        if ($limits !== '' && $lines !== []) {
            $lines[] = '- '.$limits;
        }

        return implode("\n", $lines);
    }
}
