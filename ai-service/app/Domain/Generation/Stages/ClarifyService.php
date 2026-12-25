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
use App\Domain\Requirements\ScopeLimits;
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

        $outcome['value']['modules'] = self::onlyWhatTheyNamed(
            self::tickIndustry(TeamModules::arrange($session, $pack, $outcome['value']['modules']), (string) $session->intent_text),
            (string) $session->intent_text,
        );
        // 客户亲口划的范围（不要哪些、别单开哪些、就要哪几个）：卡上默认不勾，硬约束（狠测 P5）
        $outcome['value']['modules'] = ScopeLimits::of($session)->applyToModules($outcome['value']['modules']);
        // 客户原话里已经说了做法的题（「店名手打」），推荐答案跟着他的话走，不推荐相反的（计划模式复测 N7）
        $outcome['value']['questions'] = self::alignWithWords((array) ($outcome['value']['questions'] ?? []), trim((string) $session->intent_text."\n".(string) $supplement));

        // 复测 F17：第二轮追问模型没再给 said_parse 时，留着上一轮抽到的（不拿空的盖掉）
        $sp = \App\Domain\Generation\Followthrough\SaidParse::KEY;
        if (($outcome['value'][$sp] ?? []) === [] && is_array($previous->get($sp)) && $previous->get($sp) !== []) {
            unset($outcome['value'][$sp]);
        }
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
                // 复测 F17（HK17）：说法识别的模型兜底——规则认不准的那几句，顺带在这一次调用里让模型结构化抽一次（没有可疑句子时一个字都不加）
                SessionContextBridge::withMemory($session, self::withScope($session, $prompt['user']).\App\Domain\Generation\Followthrough\SaidParse::promptSection((string) $session->intent_text)),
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

        // 已经到上限，或者客户刚说了「都按推荐来」：不再问，直接放行。按推荐来还接着追问两轮，是小白最烦的一步
        if ($askedRounds >= self::MAX_CLARIFY_ROUNDS || $current->get('adopted_all') === true) {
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
    public function adoptRecommended(AiGenSession $session, bool $confirm = false, ?int $userId = null, array $typed = []): AiGenBlueprint
    {
        if ($session->stage !== Stage::Clarify) {
            throw StageConflictException::wrongStage($session->stage, Stage::Clarify);
        }

        $current = $this->blueprints->latest($session);
        // 「别的都按你说的来，返修…别另开」：这句话里新划的范围也要算上，按推荐勾模块前先裁
        $current = $current->with('modules', ScopeLimits::of($session)->applyToModules($current->modules()));
        $answers = $current->answers();
        $typedKeys = [];

        foreach ($current->questions() as $question) {
            $key = (string) ($question['key'] ?? '');
            $optionKeys = array_map(static fn ($o): string => (string) (is_array($o) ? ($o['key'] ?? '') : ''), is_array($question['options'] ?? null) ? $question['options'] : []);
            $said = array_values(array_intersect(array_map('strval', (array) ($typed[$key] ?? [])), $optionKeys));

            // 他打字答了这道题：按他答的，不套推荐
            if ($said !== []) {
                $answers[$key] = $said;
                $typedKeys[] = $key;

                continue;
            }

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

        return $this->submitAnswers($session, $selected, $answers, $confirm, $userId, true, $typedKeys, $current->modules());
    }

    /** 客户亲口划的范围写进提示词：模型照着出卡，程序再按它裁 */
    private static function withScope(AiGenSession $session, string $user): string
    {
        $scope = ScopeLimits::of($session)->promptText();

        return $scope === '' ? $user : $user."\n\n".$scope;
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
        array $typedKeys = [],
        ?array $modules = null,
    ): AiGenBlueprint {
        if ($session->stage !== Stage::Clarify) {
            throw StageConflictException::wrongStage($session->stage, Stage::Clarify);
        }

        $current = $this->blueprints->latest($session);

        // 按范围裁过的模块（带 scope_note）：保存时用它，卡片上看得到为什么没勾
        if ($modules !== null) {
            $current = $current->with('modules', $modules);
        }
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
            $chosen = self::chosen($current, $normalizedAnswers, $adopted);
            // 打字答的题是他自己选的，不算推荐带出来的
            foreach ($typedKeys as $key) {
                if (($normalizedAnswers[$key] ?? []) !== []) {
                    $chosen[$key] = array_values((array) $normalizedAnswers[$key]);
                }
            }
            $blueprint = $blueprint->with('chosen_answers', $chosen)
                // 客户说了「都按推荐来」：复核不再出追问卡，按推荐往下走（见 review）
                ->with('adopted_all', $adopted);
        }

        $record = $this->blueprints->save($session, Stage::Clarify, $blueprint, 'human', $userId);

        if ($confirm) {
            $this->sessions->confirmStage($session, $userId);
        }

        return $record;
    }

    // ---------- 模型输出解释 ----------

    /** 「只要两张表」「就两张表」「就做一个台账」：用户自己把范围限死了，模块少是对的，别逼模型凑数 */
    private static function wantsOnlyAFew(string $intent): bool
    {
        return self::fewCount($intent) !== null;
    }

    /** 用户限定的张数；没限定返回 null */
    public static function fewCount(string $intent): ?int
    {
        $n = '(一两|[一二两三12３3])';
        if (preg_match('/(?:只要|只需要?|只做|只建|只有|就要|就做|就建|就|仅需?|一共|总共)[^，。；\n]{0,6}?(?<![\d一二三四五六七八九十])'.$n.'\s*(?:张|个|份)\s*(?:表|单|台账|模块|登记)/u', $intent, $m) !== 1
            && preg_match('/(?<![\d一二三四五六七八九十])'.$n.'\s*(?:张|个|份)\s*(?:表|单|台账|模块)(?:就够了?|就行了?|就好|足够)/u', $intent, $m) !== 1) {
            return null;
        }

        return ['一两' => 2, '一' => 1, '1' => 1, '二' => 2, '两' => 2, '2' => 2, '三' => 3, '3' => 3, '３' => 3][$m[1]] ?? null;
    }

    /**
     * 话里说到的行业特征，把对应的可选模块默认勾上（product/45 S6）：
     * 「我是一家化工厂」「危化品仓库」→ 危险化学品管理。客户说了「就两张表」时由 onlyWhatTheyNamed 再收回去。
     *
     * @param  array<int, array>  $modules
     * @return array<int, array>
     */
    public static function tickIndustry(array $modules, string $intent): array
    {
        // 说法（正则里的一组候选词）=> 要勾上的模块名
        $rules = [
            '化工|危化|危险化学品|危险品|剧毒|易制毒|易制爆|易燃易爆|重大危险源' => '/危险化学品|危化/u',
            // 制造业质量管理专家的切削刀具细分（product/48）：说到哪类刀具就勾刀具分品类检验
            '刀具|刃具|工具厂|铣刀|铰刀|钻头|麻花钻|丝锥|板牙|车刀|刀片|镗刀|拉刀|锯片|成形刀|成型刀|滚刀|插齿刀|可转位|硬质合金刀|超硬刀|PCD|CBN' => '/^刀具分品类/u',
            '涂层|热处理' => '/^刀具涂层/u',
            '试切|刀具寿命|寿命验证|寿命试验' => '/^刀具试切/u',
            '重磨|刃磨|修磨|再涂层' => '/^刀具重磨/u',
            'IATF|16949|汽车|APQP|PPAP' => '/质量策划|APQP/u',
        ];

        foreach ($rules as $words => $module) {
            // 「不涉及危化品」「没有危险化学品」「产品没有涂层」是在排除
            $rest = (string) preg_replace('/(?:不|没|无|免)[^，,。；;]{0,4}?(?:'.$words.')/u', '', $intent);

            if (preg_match('/'.$words.'/u', $rest) !== 1) {
                continue;
            }

            foreach ($modules as $i => $m) {
                if (preg_match($module, (string) ($m['name'] ?? '')) === 1) {
                    $modules[$i]['recommended'] = true;
                    $modules[$i]['selected'] = true;
                }
            }
        }

        return $modules;
    }

    /** 手填一类的说法 / 从别处选一类的说法 */
    private const HAND_WORDS = '/手打|手填|手写|手输|手工(?:填|输|录|写)|直接(?:填|输|写|打)|自己(?:填|打|写|输)/u';

    private const PICK_WORDS = '/从.{0,10}?(?:选|带)|下拉|选择|关联|自动带出|带出/u';

    /**
     * 推荐答案不能和客户原话相反（计划模式复测 N7）：
     * - 选项原文就在客户话里（「按月盘点」），只推荐它；
     * - 客户说了某样东西「手打 / 手填」或「从××选」，这道题又是在问「手填还是选」，推荐和他说的一致的那几项。
     *
     * @param  array<int, array<string, mixed>>  $questions
     * @return array<int, array<string, mixed>>
     */
    public static function alignWithWords(array $questions, string $said): array
    {
        $fold = static fn (string $t): string => (string) preg_replace('/[\s，,。；;：:、（）()「」"\'“”]+/u', '', $t);
        $text = $fold($said);
        $clauses = array_values(array_filter(array_map('trim', preg_split('/[，,。；;：:、（）()\n]+/u', $said) ?: [])));

        foreach ($questions as $q => $question) {
            $options = is_array($question['options'] ?? null) ? $question['options'] : [];
            $labels = array_map(static fn ($o): string => (string) ($o['label'] ?? ''), $options);
            $want = [];

            foreach ($labels as $i => $label) {
                $l = $fold($label);
                if (mb_strlen($l) >= 4 && $text !== '' && str_contains($text, $l)) {
                    $want[$i] = true;
                }
            }

            if ($want === []) {
                $hand = array_filter($labels, static fn (string $l): bool => preg_match(self::HAND_WORDS, $l) === 1 || preg_match('/手工|手动|手输|填写|输入/u', $l) === 1 && preg_match(self::PICK_WORDS, $l) !== 1);
                $pick = array_filter($labels, static fn (string $l): bool => preg_match(self::PICK_WORDS, $l) === 1 && preg_match(self::HAND_WORDS, $l) !== 1);

                if ($hand !== [] && $pick !== []) {
                    $title = (string) ($question['title'] ?? '');
                    foreach ($clauses as $clause) {
                        $isHand = preg_match(self::HAND_WORDS, $clause) === 1;
                        $isPick = ! $isHand && preg_match(self::PICK_WORDS, $clause) === 1;
                        if (! $isHand && ! $isPick) {
                            continue;
                        }
                        $subject = $fold((string) preg_replace([self::HAND_WORDS, self::PICK_WORDS], '', $clause));
                        $about = false;
                        for ($i = 0; $i + 2 <= mb_strlen($subject); $i++) {
                            if (str_contains($title, mb_substr($subject, $i, 2))) {
                                $about = true;
                                break;
                            }
                        }
                        if ($about) {
                            $want = array_fill_keys(array_keys($isHand ? $hand : $pick), true);
                            break;
                        }
                    }
                }
            }

            if ($want !== []) {
                foreach ($options as $i => $option) {
                    $questions[$q]['options'][$i]['recommended'] = isset($want[$i]);
                }
            }

            // W3：按原话对上了几个，单选题也只留一个推荐（客户原话里先说到的那个）
            if (($question['type'] ?? 'single') === 'single' && is_array($questions[$q]['options'] ?? null)) {
                $first = null;
                foreach ($questions[$q]['options'] as $i => $option) {
                    if (($option['recommended'] ?? false) && isset($want[$i])) {
                        $at = mb_strpos($text, $fold((string) ($option['label'] ?? '')));
                        if ($at !== false && ($first === null || $at < $first[1])) {
                            $first = [$i, $at];
                        }
                    }
                }
                $questions[$q]['options'] = self::singleRecommendation($questions[$q]['options'], $first[0] ?? null);
            }
        }

        return $questions;
    }

    /**
     * 单选题只留一个推荐：给了 $keep 就留它，否则留第一个标了推荐的。
     *
     * @param  array<int, array<string, mixed>>  $options
     * @return array<int, array<string, mixed>>
     */
    public static function singleRecommendation(array $options, ?int $keep = null): array
    {
        if ($keep === null) {
            foreach ($options as $i => $option) {
                if ($option['recommended'] ?? false) {
                    $keep = $i;
                    break;
                }
            }
        }

        if ($keep === null) {
            return $options;
        }

        foreach ($options as $i => $option) {
            $options[$i]['recommended'] = $i === $keep;
        }

        return $options;
    }

    /**
     * 用户说了「就两张表：巡检记录和整改单」，卡片上就只默认勾这两个。
     * 名字对得上的勾上，其余照样列出来但不勾、不标推荐；名字一个都对不上时按推荐顺序只勾前几个。
     *
     * @param  array<int, array>  $modules
     * @return array<int, array>
     */
    public static function onlyWhatTheyNamed(array $modules, string $intent): array
    {
        $count = self::fewCount($intent);

        if ($count === null || $modules === []) {
            return $modules;
        }

        // 「就三张表：门店档案（门店名称、店长、地址）；巡检单（…）；整改单」：括号里是字段，表名按「；」分（复测 N7）
        $named = \App\Domain\Requirements\ScopeLimits::fromSayings([$intent])->only;
        if ($named === [] && preg_match('/(?:张|个|份)\s*(?:表|单|台账|模块|登记)[^:：\n]{0,4}[:：]\s*([^。；;\n]{2,60})/u', $intent, $m) === 1) {
            $named = array_values(array_filter(array_map('trim', preg_split('/[、,，和与及]|以及/u', $m[1]) ?: []), static fn (string $x): bool => mb_strlen($x) >= 2));
        }

        $hit = static function (array $module) use ($named): bool {
            $name = (string) ($module['name'] ?? '');
            foreach ($named as $want) {
                if ($name !== '' && (str_contains($name, $want) || str_contains($want, $name) || \App\Domain\Requirements\Names::score($name, $want) >= 2)) {
                    return true;
                }
            }

            return false;
        };

        $matched = $named !== [] ? array_filter($modules, $hit) : [];
        $left = $count;

        foreach ($modules as $i => $module) {
            $keep = $matched !== [] ? array_key_exists($i, $matched) : ((bool) ($module['recommended'] ?? true) && $left > 0);
            if ($keep) {
                $left--;
            }
            $modules[$i]['selected'] = $keep;
            $modules[$i]['recommended'] = $keep;
        }

        return $modules;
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
                'summary' => self::summaryOf($json),
                'modules' => $modules,
                'questions' => $questions,
                // 复测 F17：模型兜底抽出的审批分档 / 生成规则（只认问过的那几句）
                \App\Domain\Generation\Followthrough\SaidParse::KEY => \App\Domain\Generation\Followthrough\SaidParse::normalize($json[\App\Domain\Generation\Followthrough\SaidParse::KEY] ?? null, $intent),
            ],
            'validation' => $validation,
        ];
    }

    /** 模型有时把摘要写进 app 里、最外层是空的；太长时停在一句话说完的地方，不从中间切断 */
    private static function summaryOf(array $json): string
    {
        foreach ([$json['summary'] ?? null, data_get($json, 'app.summary')] as $summary) {
            $summary = is_scalar($summary) ? trim((string) $summary) : '';
            if ($summary === '') {
                continue;
            }
            if (mb_strlen($summary) <= 200) {
                return $summary;
            }
            $head = mb_substr($summary, 0, 200);

            return preg_match('/^(.{20,}[。！？!?])/su', $head, $m) === 1 ? $m[1] : \App\Domain\Generation\Turn\TurnStream::endSentence($summary, 200);
        }

        return '';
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

            // W3（大系统验证问题 4）：单选题只能推荐一个，两个相反的选项都标推荐，客户不知道听哪个
            if ($type === 'single') {
                $options = self::singleRecommendation($options);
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
