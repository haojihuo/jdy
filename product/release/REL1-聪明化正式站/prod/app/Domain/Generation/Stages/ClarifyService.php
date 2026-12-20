<?php

namespace App\Domain\Generation\Stages;

use App\Domain\Expert\ExpertTeam;
use App\Domain\Expert\GenericMode;
use App\Domain\Expert\KnowledgePack;
use App\Domain\Expert\SessionContextBridge;
use App\Domain\Expert\SessionExpert;
use App\Domain\Expert\TeamModules;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Contract\BlueprintKeyGenerator;
use App\Domain\Generation\Contract\StageContracts;
use App\Domain\Generation\Contract\ValidationIssue;
use App\Domain\Generation\Contract\ValidationResult;
use App\Domain\Generation\Exceptions\BlueprintValidationException;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\GenerationFailedException;
use App\Domain\Generation\GenerationRunner;
use App\Domain\Generation\Prompt\ClarifyPrompt;
use App\Domain\Generation\Prompt\ClarifyReviewPrompt;
use App\Domain\Generation\Prompt\PromptAugment;
use App\Domain\Generation\Prompt\PromptLibrary;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\SessionStatus;
use App\Domain\Generation\Stage;
use App\Models\AiGenBlueprint;
use App\Models\AiGenSession;
use Illuminate\Support\Facades\Log;

/**
 * 阶段 1-2：意图识别 + 结构化追问。
 *
 * 产出「模块清单 + 澄清问卷」，用户勾选后回填成蓝图的 answers，
 * 下游的目录树阶段就只看勾选结果，不再看那句模糊的原始需求。
 */
class ClarifyService
{
    /** 少于这个数说明模型没认真拆，值得回灌重来 */
    private const MIN_MODULES = 3;

    /**
     * 多了不算错，用户可以取消勾选，只提示。
     *
     * 有专家时这个数不该拦人：ERP、安全生产这类系统本来就有十几二十个模块，
     * 按 16 提示只会教会用户忽略提示。
     */
    private const SOFT_MAX_MODULES = 16;

    private const SOFT_MAX_MODULES_WITH_EXPERT = 40;

    private const SOFT_MAX_QUESTIONS = 8;

    /**
     * 专家最多追问三轮。
     *
     * 一轮问不透，客户的一句话撑不起一套系统；问过三轮还没问清，多半是问题
     * 出得不好，再问下去客户就直接关掉了。
     */
    public const MAX_CLARIFY_ROUNDS = 3;

    /** 用户自己填写的答案的前缀：answers 里存成 "custom:先付 30% 定金再签合同" */
    public const CUSTOM_PREFIX = 'custom:';

    public const CUSTOM_MAX_CHARS = 100;

    private const KNOWN_DOMAINS = ['crm', 'erp', 'oa', 'hrm', 'scm', 'project', 'finance', 'asset', 'quality', 'other'];

    public function __construct(
        private readonly GenerationRunner $runner,
        private readonly SessionService $sessions,
        private readonly BlueprintRepository $blueprints,
        private readonly PromptLibrary $prompts,
        private readonly SessionExpert $sessionExpert,
    ) {}

    /**
     * @throws GenerationFailedException
     * @throws StageConflictException
     */
    public function generate(AiGenSession $session, ?string $supplement = null): AiGenBlueprint
    {
        // 补充的这句话里提到了新领域（「还要管安全生产」），先把对应的专家请进来再重新理解
        if (trim((string) $supplement) !== '') {
            $this->sessionExpert->expandFor($session, (string) $supplement);
        }

        $pack = ExpertTeam::hasMembers($session) ? ExpertTeam::clarifyPack($session) : $session->knowledgePack();
        $hasExpert = ! $pack->isEmpty();
        $round = $hasExpert ? (int) ($session->clarify_round ?? 0) + 1 : 1;

        if ($hasExpert && $round > self::MAX_CLARIFY_ROUNDS) {
            throw StageConflictException::clarifyRoundsExhausted(self::MAX_CLARIFY_ROUNDS);
        }

        $previous = $this->blueprints->latest($session);
        $session = $this->sessions->beginGeneration($session, Stage::Clarify);

        // 需要时先联网补行业知识；客户补充了新内容会重新判断一次
        GenericMode::ensureResearch($session, 'clarify', (string) $supplement);

        try {
            $outcome = $this->understand($session, $pack, $previous, $supplement, $round);
        } catch (GenerationFailedException $e) {
            $this->sessions->failGeneration($session, $e->getMessage());

            throw $e;
        }

        $outcome['value']['modules'] = TeamModules::arrange($session, $pack, $outcome['value']['modules']);

        $blueprint = $previous->withMerge($outcome['value']);

        // 第二轮起答案要留着：这一轮的问题本来就是照着上一轮的答案出的，
        // 清空等于让客户把刚答完的再答一遍
        $blueprint = $round > 1
            ? $blueprint->with('answers', $this->keepAnswers($previous->answers(), $blueprint->questions()))
            : $blueprint->with('answers', []);

        if ($hasExpert) {
            $session->update(['clarify_round' => $round]);
        }

        return $this->sessions->completeGeneration($session, Stage::Clarify, $blueprint, $session->user_id);
    }

    /**
     * 问模型一次。多专家的结果怎么都过不了校验时，退回只用主专家的蓝本再来一次 ——
     * 子专家的核心模块由 TeamModules 直接从蓝本补，不能因为请了人反而生成不出来。
     *
     * @return array{value: array, validation: ValidationResult, thinking?: string}
     *
     * @throws GenerationFailedException
     */
    private function understand(AiGenSession $session, KnowledgePack $pack, Blueprint $previous, ?string $supplement, int $round): array
    {
        $members = ExpertTeam::members($session);

        try {
            return $this->ask($session, $pack, $members, $previous, $supplement, $round);
        } catch (GenerationFailedException $e) {
            // 网络、额度这类问题换个提示词也没用；没有主专家时也没有可退的
            if ($members === [] || $e->isTransport || ExpertTeam::lead($session) === null) {
                throw $e;
            }

            Log::warning('ai.clarify.team_fallback', ['session_id' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 300)]);

            $lead = ExpertTeam::lead($session);

            return $this->ask($session, $lead['expert']->knowledgePack($lead['version']), [], $previous, $supplement, $round);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $members  这一次真的用到的子专家
     *
     * @throws GenerationFailedException
     */
    private function ask(AiGenSession $session, KnowledgePack $pack, array $members, Blueprint $previous, ?string $supplement, int $round): array
    {
        $hasExpert = ! $pack->isEmpty();
        $studio = $session->isStudio();

        $prompt = $this->prompts->build(Stage::Clarify, [
            'session' => $session,
            'variant' => $hasExpert ? 'expert' : '',
            'studio' => $studio,
            'intent' => (string) $session->intent_text,
            'supplement' => $supplement,
            'pack' => $pack,
            'persona' => $session->expert?->persona,
            'members' => array_map(static fn (array $m): array => ['expert_id' => $m['expert_id'], 'name' => $m['name'], 'scope' => $m['scope']], $members),
            'uncovered' => $studio ? ($session->routing_json['uncovered'] ?? []) : [],
            'round' => $round,
            'max_rounds' => self::MAX_CLARIFY_ROUNDS,
            // 第二轮起要带上已经答过的，否则模型会把同样的题再问一遍
            'answers' => $round > 1 ? $previous->answers() : [],
            'answer_digest' => $round > 1 ? self::answerDigest($previous) : [],
        ]);

        // 主专家统筹、子专家的蓝本一起进这次调用；调用结束才算做完
        $lead = ExpertTeam::lead($session);
        $working = $lead === null ? [] : [[$lead['expert_id'], '需求分析与整体规划']];

        foreach ($members as $member) {
            $working[] = [$member['expert_id'], $member['scope']];
        }

        foreach ($working as [$id, $scope]) {
            ExpertTeam::announce($session, $id, $scope);
        }

        try {
            return $this->runner->run(
                $session,
                Stage::Clarify,
                $prompt['system'],
                SessionContextBridge::withMemory($session, $prompt['user']),
                fn (array $json): array => $this->interpret($json, $hasExpert, $studio, (string) $session->intent_text),
                $prompt['options'],
            );
        } finally {
            foreach ($working as [$id, $scope]) {
                ExpertTeam::announce($session, $id, $scope, 'done');
            }
        }
    }

    /**
     * 需求复核：答案提交之后、规划目录之前，问模型一句「可以开始了吗」。
     *
     * 明确 → 当场确认澄清阶段，调用方接着去规划目录；
     * 不明确 → 把追问题追加到问卷里（标 follow_up），会话留在澄清阶段等客户再答。
     * 复核本身出错不拦路：按明确处理，最多就是目录阶段多猜几处。
     *
     * @return array{clear: bool, points: array<int, string>, thinking: string, record: AiGenBlueprint|null}
     *
     * @throws StageConflictException
     */
    public function review(AiGenSession $session, ?int $userId = null): array
    {
        if ($session->stage !== Stage::Clarify) {
            throw StageConflictException::wrongStage($session->stage, Stage::Clarify);
        }

        $current = $this->blueprints->latest($session);
        $round = (int) ($session->clarify_round ?? 0);
        $askedRounds = max(1, $round);

        // 已经到上限：不再问，直接放行
        if ($askedRounds >= self::MAX_CLARIFY_ROUNDS) {
            $this->sessions->confirmStage($session, $userId);

            return ['clear' => true, 'points' => [], 'thinking' => '', 'record' => $this->blueprints->latestRecord($session, Stage::Clarify)];
        }

        $session = $this->sessions->beginGeneration($session, Stage::Clarify);
        $prompt = new ClarifyReviewPrompt;
        $context = [
            'persona' => $session->expert?->persona,
            'intent' => (string) $session->intent_text,
            'modules' => array_values(array_filter($current->modules(), static fn (array $m): bool => (bool) ($m['selected'] ?? false))),
            'answer_digest' => self::answerDigest($current),
            'round' => $askedRounds,
            'max_rounds' => self::MAX_CLARIFY_ROUNDS,
        ];

        try {
            $outcome = $this->runner->run(
                $session,
                Stage::Clarify,
                $prompt->system($context),
                // 附件里写清楚的事不能再拿来问客户，所以复核也要看到附件和记住的偏好
                SessionContextBridge::withMemory($session, PromptAugment::withData(PromptAugment::data($session, Stage::Clarify->value), $prompt->user($context))),
                fn (array $json): array => $this->interpretReview($json),
                $prompt->options(),
            );
        } catch (GenerationFailedException $e) {
            Log::warning('ai.clarify.review_failed', ['session_id' => $session->id, 'error' => $e->getMessage()]);

            $session->update(['status' => SessionStatus::Active->value]);
            $this->sessions->confirmStage($session, $userId);

            return ['clear' => true, 'points' => [], 'thinking' => '', 'record' => $this->blueprints->latestRecord($session, Stage::Clarify)];
        }

        $value = $outcome['value'];

        if ($value['clear'] || $value['questions'] === []) {
            $session->update(['status' => SessionStatus::Active->value]);
            $this->sessions->confirmStage($session, $userId);

            return ['clear' => true, 'points' => [], 'thinking' => $outcome['thinking'], 'record' => $this->blueprints->latestRecord($session, Stage::Clarify)];
        }

        $nextRound = $askedRounds + 1;
        $followUps = array_map(
            static fn (array $q): array => $q + ['follow_up' => true, 'round' => $nextRound],
            $value['questions'],
        );

        // 新题的 key 不能撞上旧题，否则旧答案会被当成新题的答案
        $existingKeys = array_map(static fn (array $q): string => (string) ($q['key'] ?? ''), $current->questions());

        foreach ($followUps as $i => $q) {
            if (in_array($q['key'], $existingKeys, true)) {
                $followUps[$i]['key'] = $q['key'].'_r'.$nextRound;
            }
        }

        $blueprint = $current->with('questions', array_merge($current->questions(), $followUps));
        $record = $this->sessions->completeGeneration($session, Stage::Clarify, $blueprint, $userId);
        $session->update(['clarify_round' => $nextRound]);

        return ['clear' => false, 'points' => $value['points'], 'thinking' => $outcome['thinking'], 'record' => $record];
    }

    /** @return array{value: array{clear: bool, points: array<int, string>, questions: array<int, array>}, validation: ValidationResult} */
    private function interpretReview(array $json): array
    {
        $validation = new ValidationResult;

        if (! array_key_exists('clear', $json)) {
            $validation->add(ValidationIssue::error('review.missing_clear', '输出缺少 clear 字段。', 'clear', '补上布尔字段 clear。'));

            return ['value' => ['clear' => true, 'points' => [], 'questions' => []], 'validation' => $validation];
        }

        $clear = filter_var($json['clear'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? true;
        $points = array_values(array_filter(array_map(
            static fn ($p): string => mb_substr(trim((string) $p), 0, 40),
            is_array($json['unclear_points'] ?? null) ? $json['unclear_points'] : [],
        ), static fn (string $p): bool => $p !== ''));

        $questions = $clear
            ? []
            : array_slice($this->normalizeQuestions(is_array($json['follow_up_questions'] ?? null) ? $json['follow_up_questions'] : [], $validation, true), 0, ClarifyReviewPrompt::MAX_FOLLOW_UPS);

        return [
            'value' => ['clear' => $clear, 'points' => array_slice($points, 0, 3), 'questions' => $questions],
            'validation' => $validation,
        ];
    }

    /**
     * 一键采用专家的全部推荐答案。
     *
     * 客户往往不知道该选什么，一整屏的单选题是最容易让人放弃的一步。让他能
     * 一下按完，再回头改那几个他真有主意的题。
     *
     * @throws BlueprintValidationException
     * @throws StageConflictException
     */
    public function adoptRecommended(AiGenSession $session, bool $confirm = false, ?int $userId = null): AiGenBlueprint
    {
        if ($session->stage !== Stage::Clarify) {
            throw StageConflictException::wrongStage($session->stage, Stage::Clarify);
        }

        $current = $this->blueprints->latest($session);
        $answers = $current->answers();

        foreach ($current->questions() as $question) {
            $key = (string) ($question['key'] ?? '');
            $multiple = ($question['type'] ?? 'single') === 'multiple';
            $picked = [];

            foreach (is_array($question['options'] ?? null) ? $question['options'] : [] as $option) {
                if (! ($option['recommended'] ?? false)) {
                    continue;
                }

                $picked[] = (string) ($option['key'] ?? '');

                if (! $multiple) {
                    break;
                }
            }

            // 模型偶尔一个 recommended 都不标。单选题退而取第一个选项，
            // 总比让「全部采用推荐」按完还留着必填红字强
            if ($picked === [] && ! $multiple) {
                $first = (is_array($question['options'] ?? null) ? $question['options'] : [])[0] ?? null;

                if ($first !== null) {
                    $picked[] = (string) ($first['key'] ?? '');
                }
            }

            if ($picked !== []) {
                $answers[$key] = $picked;
            }
        }

        $selected = array_values(array_map(
            static fn (array $m): string => (string) ($m['key'] ?? ''),
            array_filter($current->modules(), static fn (array $m): bool => (bool) ($m['selected'] ?? $m['recommended'] ?? true)),
        ));

        return $this->submitAnswers($session, $selected, $answers, $confirm, $userId, true);
    }

    /**
     * 新一轮的问卷里还在的题，答案照旧带过来。
     *
     * @param  array<string, mixed>  $previous
     * @param  array<int, array>  $questions
     * @return array<string, mixed>
     */
    private function keepAnswers(array $previous, array $questions): array
    {
        $kept = [];

        foreach ($questions as $question) {
            $key = (string) ($question['key'] ?? '');

            if ($key !== '' && array_key_exists($key, $previous)) {
                $kept[$key] = $previous[$key];
            }
        }

        return $kept;
    }

    /**
     * 回填用户的勾选结果。
     *
     * @param  array<int, string>  $selectedModuleKeys
     * @param  array<string, string|array>  $answers  问题 key => 选项 key（多选为数组）
     * @param  bool  $adopted  「按推荐来」带出来的，不是客户自己选的
     *
     * @throws BlueprintValidationException
     * @throws StageConflictException
     */
    public function submitAnswers(
        AiGenSession $session,
        array $selectedModuleKeys,
        array $answers,
        bool $confirm = true,
        ?int $userId = null,
        bool $adopted = false,
    ): AiGenBlueprint {
        if ($session->stage !== Stage::Clarify) {
            throw StageConflictException::wrongStage($session->stage, Stage::Clarify);
        }

        $current = $this->blueprints->latest($session);
        $validation = new ValidationResult;

        $modules = $this->applySelection($current->modules(), $selectedModuleKeys, $validation);
        $normalizedAnswers = $this->validateAnswers($current->questions(), $answers, $validation);

        if (! $validation->passed()) {
            throw BlueprintValidationException::of($validation);
        }

        $blueprint = $current
            ->with('modules', $modules)
            ->with('answers', $normalizedAnswers);

        if ($session->isStudio()) {
            $blueprint = $blueprint->with('chosen_answers', self::chosen($current, $normalizedAnswers, $adopted));
        }

        $record = $this->blueprints->save($session, Stage::Clarify, $blueprint, 'human', $userId);

        if ($confirm) {
            $this->sessions->confirmStage($session, $userId);
        }

        return $record;
    }

    // ---------- 模型输出解释 ----------

    /** 「只要两张表」「就做一个台账」：用户自己把范围限死了，模块少是对的，别逼模型凑数 */
    private static function wantsOnlyAFew(string $intent): bool
    {
        return preg_match('/(?:只要|只需要?|只做|只建|就要|就做|就建|仅需?|一共|总共)[^，。；\n]{0,6}?(?<![\d一二三四五六七八九十])(?:一两|[一二两12])\s*(?:张|个|份)\s*(?:表|单|台账|模块|登记)/u', $intent) === 1;
    }

    /**
     * @return array{value: array|null, validation: ValidationResult}
     */
    private function interpret(array $json, bool $hasExpert = false, bool $studio = false, string $intent = ''): array
    {
        $validation = StageContracts::validateShape(Stage::Clarify, $json);

        if (! $validation->passed()) {
            return ['value' => null, 'validation' => $validation];
        }

        $modules = $this->normalizeModules($json['modules'], $validation);
        $questions = $this->normalizeQuestions($json['questions'], $validation, $studio);

        if (count($modules) < (self::wantsOnlyAFew($intent) ? 1 : self::MIN_MODULES)) {
            $validation->add(ValidationIssue::error(
                'clarify.too_few_modules',
                '有效模块只有 '.count($modules).' 个，不足以构成一套系统。',
                'modules',
                '给出 6~12 个业务模块，每个都要有 key 和中文 name。',
            ));
        }

        $softMax = $hasExpert ? self::SOFT_MAX_MODULES_WITH_EXPERT : self::SOFT_MAX_MODULES;

        if (count($modules) > $softMax) {
            $validation->add(ValidationIssue::warning(
                'clarify.many_modules',
                '模块数量偏多（'.count($modules).' 个），可在下一步取消勾选不需要的模块。',
                'modules',
            ));
        }

        if ($questions === []) {
            $validation->add(ValidationIssue::info(
                'clarify.no_questions',
                'AI 认为需求已经足够明确，没有额外要确认的问题。',
                'questions',
            ));
        }

        $appName = trim((string) data_get($json, 'app.name', ''));

        return [
            'value' => [
                'domain' => $this->normalizeDomain($json['domain'] ?? null),
                // 平台 system_apps.name 上限 50
                'app' => ['name' => $appName !== '' ? mb_substr($appName, 0, 50) : '新建应用'],
                'summary' => mb_substr(trim((string) ($json['summary'] ?? '')), 0, 200),
                'modules' => $modules,
                'questions' => $questions,
            ],
            'validation' => $validation,
        ];
    }

    private function normalizeDomain(mixed $domain): string
    {
        $value = strtolower(trim((string) $domain));

        return in_array($value, self::KNOWN_DOMAINS, true) ? $value : 'other';
    }

    /** @return array<int, array> */
    private function normalizeModules(array $raw, ValidationResult $validation): array
    {
        $keys = new BlueprintKeyGenerator;
        $modules = [];

        foreach ($raw as $index => $item) {
            if (! is_array($item)) {
                continue;
            }

            $name = trim((string) ($item['name'] ?? ''));

            if ($name === '') {
                $validation->add(ValidationIssue::error(
                    'clarify.module_name_empty',
                    '第 '.($index + 1).' 个模块没有中文名称。',
                    "modules.{$index}.name",
                    '每个模块都要有 name 字段。',
                ));

                continue;
            }

            $recommended = (bool) ($item['recommended'] ?? true);

            $modules[] = [
                'key' => $keys->generate($item['key'] ?? null, '', 'module_'.($index + 1)),
                'name' => mb_substr($name, 0, 30),
                'description' => mb_substr(trim((string) ($item['description'] ?? '')), 0, 120),
                'recommended' => $recommended,
                'needsApproval' => (bool) ($item['needsApproval'] ?? false),
                'needsPrint' => (bool) ($item['needsPrint'] ?? false),
                // 推荐的默认打勾，用户可以一路点下去
                'selected' => $recommended,
            ];
        }

        return $modules;
    }

    /** @return array<int, array> */
    private function normalizeQuestions(array $raw, ValidationResult $validation, bool $studio = false): array
    {
        $max = $studio ? ClarifyPrompt::STUDIO_MAX_QUESTIONS : self::SOFT_MAX_QUESTIONS;
        $keys = new BlueprintKeyGenerator;
        $questions = [];

        foreach ($raw as $index => $item) {
            if (! is_array($item)) {
                continue;
            }

            $title = trim((string) ($item['title'] ?? ''));

            if ($title === '') {
                continue;
            }

            $type = ($item['type'] ?? 'single') === 'multiple' ? 'multiple' : 'single';
            $options = $this->normalizeOptions($item['options'] ?? []);

            // 只有一个选项的问题问了也没意义，直接丢掉而不是回灌重来
            if (count($options) < 2) {
                $validation->add(ValidationIssue::warning(
                    'clarify.question_dropped',
                    "问题「{$title}」的选项不足两个，已忽略。",
                    "questions.{$index}",
                ));

                continue;
            }

            if (count($questions) >= $max) {
                break;
            }

            // 工作台承诺每题都有推荐答案：模型漏标就推荐第一个，客户永远可以一路按推荐走
            if ($studio && ! in_array(true, array_column($options, 'recommended'), true)) {
                $options[0]['recommended'] = true;
            }

            $questions[] = [
                // 不加前缀：前端提交答案时直接用这个 key，加了前缀只是给自己找麻烦
                'key' => $keys->generate($item['key'] ?? null, '', 'question_'.($index + 1)),
                'title' => mb_substr($title, 0, 120),
                'type' => $type,
                'required' => (bool) ($item['required'] ?? true),
                'options' => $options,
                // 推荐理由。客户不知道该选什么时，看的是这一句
                'why' => mb_substr(trim((string) ($item['why'] ?? '')), 0, 200),
            ];
        }

        return $questions;
    }

    /** @return array<int, array{key: string, label: string, recommended: bool}> */
    private function normalizeOptions(mixed $raw): array
    {
        if (! is_array($raw)) {
            return [];
        }

        $keys = new BlueprintKeyGenerator;
        $options = [];

        foreach ($raw as $index => $item) {
            // 模型偶尔会直接给字符串数组
            if (is_string($item)) {
                $item = ['label' => $item];
            }

            if (! is_array($item)) {
                continue;
            }

            $label = trim((string) ($item['label'] ?? $item['name'] ?? ''));

            if ($label === '') {
                continue;
            }

            $options[] = [
                'key' => $keys->generate($item['key'] ?? $item['value'] ?? null, '', 'option_'.($index + 1)),
                'label' => mb_substr($label, 0, 60),
                'recommended' => (bool) ($item['recommended'] ?? false),
            ];
        }

        return $options;
    }

    // ---------- 人工提交校验 ----------

    /**
     * @param  array<int, array>  $modules
     * @param  array<int, string>  $selectedKeys
     * @return array<int, array>
     */
    private function applySelection(array $modules, array $selectedKeys, ValidationResult $validation): array
    {
        if ($modules === []) {
            $validation->add(ValidationIssue::error(
                'clarify.no_modules',
                '当前会话还没有模块清单，请先执行需求澄清。',
                'modules',
            ));

            return [];
        }

        $known = [];
        foreach ($modules as $module) {
            $known[(string) ($module['key'] ?? '')] = true;
        }

        $selected = [];
        foreach ($selectedKeys as $key) {
            $key = (string) $key;

            if (! isset($known[$key])) {
                $validation->add(ValidationIssue::error(
                    'clarify.unknown_module',
                    "提交了不存在的模块 {$key}。",
                    'modules',
                ));

                continue;
            }

            $selected[$key] = true;
        }

        if ($selected === []) {
            $validation->add(ValidationIssue::error(
                'clarify.nothing_selected',
                '至少要选择一个业务模块。',
                'modules',
            ));

            return $modules;
        }

        return array_map(
            static fn (array $module): array => ['selected' => isset($selected[(string) ($module['key'] ?? '')])] + $module,
            $modules,
        );
    }

    /**
     * @param  array<int, array>  $questions
     * @param  array<string, mixed>  $answers
     * @return array<string, array<int, string>>
     */
    private function validateAnswers(array $questions, array $answers, ValidationResult $validation): array
    {
        $normalized = [];

        foreach ($questions as $index => $question) {
            $key = (string) ($question['key'] ?? '');
            $title = (string) ($question['title'] ?? $key);
            $required = (bool) ($question['required'] ?? true);
            // 以前单选题多选会报错。现在 single 只是「通常只选一项」的提示：客户说
            // 「先合同后打款」和「先打款后合同」都有，那就是都有，拦着他只会逼他乱选

            $optionKeys = array_map(
                static fn (array $o): string => (string) ($o['key'] ?? ''),
                is_array($question['options'] ?? null) ? $question['options'] : [],
            );

            $given = $answers[$key] ?? null;
            $raw = array_values(array_filter(
                array_map(static fn ($v): string => trim((string) $v), is_array($given) ? $given : ($given === null ? [] : [$given])),
                static fn (string $v): bool => $v !== '',
            ));

            // 选项 key 照单全收；「custom:xxx」是用户自己填的做法，截到 100 字；其余一律丢掉
            $values = [];

            foreach ($raw as $v) {
                if (in_array($v, $optionKeys, true)) {
                    $values[] = $v;

                    continue;
                }

                if (str_starts_with($v, self::CUSTOM_PREFIX)) {
                    $text = trim(mb_substr($v, mb_strlen(self::CUSTOM_PREFIX)));

                    if ($text !== '') {
                        $values[] = self::CUSTOM_PREFIX.mb_substr($text, 0, self::CUSTOM_MAX_CHARS);
                    }
                }
            }

            $values = array_values(array_unique($values));

            if ($values === []) {
                if ($required) {
                    $validation->add(ValidationIssue::error(
                        'clarify.answer_required',
                        "问题「{$title}」必须选择。",
                        "questions.{$index}",
                    ));
                }

                continue;
            }

            $normalized[$key] = $values;
        }

        // 提交了问卷里不存在的 key 不算错，直接忽略（比如前端缓存了旧问卷）
        return $normalized;
    }

    /**
     * 哪些答案是客户自己选的。
     *
     * 问题卡打开时就勾好了推荐项，所以「提交了」不等于「他选了」，要和默认值比：
     *  - 原样提交：不算；
     *  - 只多勾了几项：多出来的算，原来就勾着的不算；
     *  - 去掉过推荐项：说明他逐项看过，留下的全算；
     *  - 没有默认勾选的题（追问题、没有推荐的题）和自己填的字：都算。
     * 追问时会把前面的答案原样带回来，没变过的题沿用上一次的结论。
     *
     * @param  array<string, array<int, string>>  $answers
     * @return array<string, array<int, string>>
     */
    private static function chosen(Blueprint $previous, array $answers, bool $adopted): array
    {
        $before = $previous->answers();
        $marked = is_array($previous->get('chosen_answers')) ? $previous->get('chosen_answers') : [];
        $chosen = [];

        foreach ($previous->questions() as $question) {
            $key = (string) ($question['key'] ?? '');
            $values = $answers[$key] ?? [];
            $old = is_array($before[$key] ?? null) ? $before[$key] : [];
            $same = $old !== [] && array_diff($values, $old) === [] && array_diff($old, $values) === [];

            if ($same || $adopted) {
                $picked = $same ? array_intersect($values, (array) ($marked[$key] ?? [])) : [];
            } else {
                $defaults = $old !== [] ? $old : self::preselected($question);
                // 上次是他自己选的，这次改了：改完的也是他选的
                $touched = ($marked[$key] ?? []) !== [] || array_diff($defaults, $values) !== [];
                $picked = $touched ? $values : array_diff($values, $defaults);
            }

            if ($picked !== []) {
                $chosen[$key] = array_values($picked);
            }
        }

        return $chosen;
    }

    /** 问题卡打开时默认勾着的选项（和前端 clarify-card 一致）。 @return array<int, string> */
    private static function preselected(array $question): array
    {
        if ($question['follow_up'] ?? false) {
            return [];
        }

        $keys = [];

        foreach (is_array($question['options'] ?? null) ? $question['options'] : [] as $option) {
            if ($option['recommended'] ?? false) {
                $keys[] = (string) ($option['key'] ?? '');
            }
        }

        return ($question['type'] ?? 'single') === 'single' ? array_slice($keys, 0, 1) : $keys;
    }

    /** @return array{options: array<int, string>, written: array<int, string>} 客户自己选的选项文字、自己填的话 */
    public static function chosenByUser(Blueprint $blueprint): array
    {
        $result = ['options' => [], 'written' => []];
        $chosen = is_array($blueprint->get('chosen_answers')) ? $blueprint->get('chosen_answers') : [];
        $answers = $blueprint->answers();

        foreach ($blueprint->questions() as $question) {
            $key = (string) ($question['key'] ?? '');
            $picked = array_intersect((array) ($chosen[$key] ?? []), (array) ($answers[$key] ?? []));

            foreach (is_array($question['options'] ?? null) ? $question['options'] : [] as $option) {
                if (in_array((string) ($option['key'] ?? ''), $picked, true)) {
                    $result['options'][] = (string) ($option['label'] ?? '');
                }
            }

            foreach ($picked as $value) {
                if (self::isCustomAnswer($value)) {
                    $result['written'][] = trim(mb_substr($value, mb_strlen(self::CUSTOM_PREFIX)));
                }
            }
        }

        return $result;
    }

    /** 「custom:xxx」→「自填：xxx」 */
    public static function customLabel(string $value): string
    {
        return '自填：'.trim(mb_substr($value, mb_strlen(self::CUSTOM_PREFIX)));
    }

    public static function isCustomAnswer(mixed $value): bool
    {
        return is_string($value) && str_starts_with($value, self::CUSTOM_PREFIX);
    }

    /** 问卷里还没答的追问题（需求复核追加的那几道） */
    public static function pendingFollowUps(Blueprint $blueprint): array
    {
        $answers = $blueprint->answers();

        return array_values(array_filter(
            $blueprint->questions(),
            static fn (array $q): bool => (bool) ($q['follow_up'] ?? false)
                && (($answers[(string) ($q['key'] ?? '')] ?? []) === []),
        ));
    }

    /** 把 answers 整理成下游提示词能直接读的「问题 → 选中文案」结构 */
    public static function answerDigest(Blueprint $blueprint): array
    {
        $answers = $blueprint->answers();
        $digest = [];

        foreach ($blueprint->questions() as $question) {
            $key = (string) ($question['key'] ?? '');
            $picked = $answers[$key] ?? [];

            if (! is_array($picked) || $picked === []) {
                continue;
            }

            $labels = [];
            foreach (is_array($question['options'] ?? null) ? $question['options'] : [] as $option) {
                if (in_array((string) ($option['key'] ?? ''), $picked, true)) {
                    $labels[] = (string) ($option['label'] ?? '');
                }
            }

            // 用户自己填的做法：带上「自填」前缀，下游提示词据此知道这是原话不是选项
            foreach ($picked as $value) {
                if (is_string($value) && str_starts_with($value, self::CUSTOM_PREFIX)) {
                    $labels[] = self::customLabel($value);
                }
            }

            if ($labels !== []) {
                $digest[] = [
                    'question' => (string) ($question['title'] ?? ''),
                    'answer' => $labels,
                ];
            }
        }

        return $digest;
    }
}
