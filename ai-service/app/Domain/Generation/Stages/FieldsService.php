<?php

namespace App\Domain\Generation\Stages;

use App\Domain\Expert\AgentPool;
use App\Domain\Expert\ExpertTeam;
use App\Domain\Expert\FormConcept;
use App\Domain\Expert\KnowledgePack;
use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Blueprint\BlueprintRepository;
use App\Domain\Generation\Contract\FieldCodeGenerator;
use App\Domain\Generation\Contract\FieldNormalizer;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Domain\Generation\Contract\FormDocumentFactory;
use App\Domain\Generation\Contract\StageContracts;
use App\Domain\Generation\Contract\ValidationIssue;
use App\Domain\Generation\Contract\ValidationResult;
use App\Domain\Generation\Exceptions\BlueprintValidationException;
use App\Domain\Generation\Exceptions\StageConflictException;
use App\Domain\Generation\GenerationFailedException;
use App\Domain\Generation\GenerationRunner;
use App\Domain\Generation\Pipeline\PipelineProgress;
use App\Domain\Generation\Prompt\PromptLibrary;
use App\Domain\Generation\SessionService;
use App\Domain\Generation\Stage;
use App\Domain\Generation\Turn\TurnContext;
use App\Domain\Memory\MemoryPrompt;
use App\Domain\Requirements\FieldsStageRequirements;
use App\Domain\Requirements\RequirementService;
use App\Infrastructure\Llm\DispatchGate;
use App\Models\AiGenBlueprint;
use App\Models\AiGenSession;

/**
 * 阶段 4：逐表单并发生成 fieldSchema。
 *
 * 一张表单一次调用。单张失败不拖累整批：失败的表单落一条 error 记在蓝图里，
 * 用户可以只重跑那一张，而不是把几十张表单的 token 重烧一遍。
 */
class FieldsService
{
    /** 少于这个数基本是模型敷衍了事 */
    private const MIN_FIELDS = 4;

    private const SOFT_MAX_FIELDS = 40;

    public function __construct(
        private readonly GenerationRunner $runner,
        private readonly SessionService $sessions,
        private readonly BlueprintRepository $blueprints,
        private readonly PromptLibrary $prompts,
        private readonly RequirementService $requirements,
    ) {}

    /**
     * 生成字段。
     *
     * @param  array<int, string>  $onlyColumnKeys  只重跑这几张表单；空数组表示全量
     *
     * @throws GenerationFailedException
     * @throws StageConflictException
     */
    public function generate(AiGenSession $session, array $onlyColumnKeys = []): AiGenBlueprint
    {
        $this->sessions->assertStageReady($session, Stage::Fields);

        $current = $this->blueprints->latest($session);
        $targets = $this->resolveTargets($current, $onlyColumnKeys);

        if ($targets === []) {
            throw StageConflictException::nothingToGenerate(Stage::Fields);
        }

        $pack = $session->knowledgePack();
        $session = $this->sessions->beginGeneration($session, Stage::Fields);

        // 每张表单一出结果就落到工作蓝图、记一笔进度、往回合里推一条 item_done：
        // 用户看着右边的目录树一张张打勾，而不是对着进度条等十分钟
        $working = $current;
        $workingFailures = (array) $current->get('field_failures', []);
        $turn = TurnContext::current();
        $labels = [];

        foreach ($targets as $key => $column) {
            $labels[$key] = (string) ($column['name'] ?? $key);
        }

        $onItem = function (string $key, mixed $outcome) use (&$working, &$workingFailures, $session, $labels, $turn): void {
            $ok = ! $outcome instanceof GenerationFailedException;

            if ($ok) {
                $forms = $working->forms();
                $forms[$key] = $outcome['value'];
                unset($workingFailures[$key]);
                $working = $working->with('forms', $forms)->with('field_failures', $workingFailures);
                $this->blueprints->saveWorking($session, $working);
            }

            PipelineProgress::itemDone($session, Stage::Fields, $key, $labels[$key] ?? $key, $ok, ['kind' => 'form']);
            $turn?->itemDone(Stage::Fields, $key, ['name' => $labels[$key] ?? $key, 'ok' => $ok, 'kind' => 'form']);
        };

        // 契约 30 · 第 3 节：用户说过的控件、选项来源、必填、默认值，逐条进提示词、逐条核对
        $requirements = new FieldsStageRequirements($this->requirements->forGeneration($session, $current), $current);
        // 复测 F8 · S1：每张表单只拿自己的那份要求（见 FieldsStageRequirements::prompt），不再一份清单发给所有表
        $memory = class_exists(MemoryPrompt::class) ? trim(MemoryPrompt::block($session)) : '';
        $agents = null;

        try {
            $requests = [];
            $owners = [];

            foreach ($targets as $key => $column) {
                $prompt = $this->prompts->build(Stage::Fields, [
                    'session' => $session,
                    'app_name' => $current->appName(),
                    'form_name' => (string) ($column['name'] ?? ''),
                    'purpose' => (string) ($column['purpose'] ?? ''),
                    'node_type' => (string) ($column['node_type'] ?? 'form'),
                    'siblings_text' => $this->siblingsText($current, $key),
                    'answers_text' => $this->answersText($current),
                    'baseline_fields_text' => $this->baselineFieldsText($pack, $key, (string) ($column['name'] ?? ''), $current),
                ]);

                $expert = $this->expertFor($session, $key, $current);
                $owners[$key] = ['expert_id' => $expert['expert_id'] ?? null, 'scope' => $labels[$key]];
                $expertText = trim((string) ($expert['prompt'] ?? ''));

                // 接在提示词库渲染之后：平台可能在后台改过字段阶段的提示词，用户的硬要求不能因此丢掉
                $requests[$key] = [
                    'system' => $prompt['system'].($expertText !== '' ? "\n\n".$expertText : ''),
                    'user' => $prompt['user'].$this->extraPrompt($memory, $requirements, (string) $key),
                    'options' => $prompt['options'],
                ];
            }

            // 契约 17 · A7：能机检的字段规则第一次不合规当错误回灌，让模型修一次；修完仍不合规降成警告放行，
            // 留给预检标出来（GenerationRulesCheck）。$ruleTries 记每张表单被规则打回过几次（AG2）
            $fieldRules = $this->fieldRules($session);
            $ruleTries = [];

            $agents = class_exists(AgentPool::class) ? AgentPool::start($session, $owners) : null;

            $batch = DispatchGate::during(fn (): bool => PipelineProgress::stopRequested($session), fn (): array => $this->runner->runBatch(
                $session,
                Stage::Fields,
                $requests,
                function (string $key, array $json) use ($targets, $fieldRules, &$ruleTries, $requirements): array {
                    $resolved = $requirements->resolve($key, $json);
                    $outcome = $requirements->check(
                        $key,
                        (string) ($targets[$key]['name'] ?? $key),
                        $this->interpret($key, $resolved['json'], $targets[$key]),
                        $resolved['errors'],
                    );

                    return $this->withRules($key, $outcome, $targets[$key], $fieldRules, $ruleTries);
                },
                [
                    'on_item' => function (string $key, mixed $outcome) use ($onItem, $agents): void {
                        $agents?->settled($key);
                        $onItem($key, $outcome);
                    },
                    'labels' => $labels,
                ],
            ));
        } catch (StageConflictException $e) {
            // 预算闸门在批次开始前就可能拦下来，别把会话留在 generating 状态
            $this->sessions->failGeneration($session, $e->getMessage());

            throw $e;
        } finally {
            $agents?->finish();
        }

        $forms = $current->forms();
        $failures = [];

        foreach ($batch['results'] as $key => $result) {
            if ($result instanceof GenerationFailedException && $result->stopped) {
                continue; // 点了停止，没做的这几张不记成失败；接着做时只补它们
            }
            if ($result instanceof GenerationFailedException) {
                $failures[$key] = $result->getMessage();
                // 失败的表单不留半成品，否则用户以为生成成功了
                unset($forms[$key]);

                continue;
            }

            $forms[$key] = $result['value'];
        }

        $blueprint = $current
            ->with('forms', $forms)
            ->with('field_failures', $failures);

        // 选项超过 200 个的要配一张基础资料表；没点名字段的「做个下拉」在这里对上号
        $blueprint = $requirements->finish($blueprint, array_keys($targets));

        // 第四批：按表单名关键词自动挂 AI 小工具（知识包生成结果默认携带工具）
        try {
            // 扩展中心总开关开着时不自动加，搭完由 ExtensionSuggest 问过再加
            $auto = (bool) config('extensions.enabled', false) ? ['blueprint' => $blueprint, 'bound' => 0] : app(\App\Tools\Binding\ToolAutoBinder::class)->apply(
                $blueprint,
                (int) $session->company_id,
                (int) ($session->user_id ?? 0),
            );
            $blueprint = $auto['blueprint'];
            if ($auto['bound'] > 0) {
                $blueprint = $blueprint->with('ai_tool_auto_bind', [
                    'bound' => $auto['bound'],
                    'ensured' => $auto['ensured'],
                ]);
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('ai_tool.auto_bind_failed', ['session' => $session->id, 'error' => $e->getMessage()]);
        }

        $record = $this->sessions->completeGeneration($session, Stage::Fields, $blueprint, $session->user_id);

        $this->requirements->saveResults($session, $requirements->results());
        $this->announce($session, $requirements->summary(array_keys($targets)));

        // 全部失败说明不是偶发问题（多半是 Key 失效或限流），当成阶段失败让用户看到
        if ($failures !== [] && count($failures) === count($targets)) {
            $this->sessions->failGeneration($session, '所有表单的字段生成都失败了：'.implode('；', $failures));
        }

        return $record;
    }

    /**
     * 人工编辑一张表单的字段。
     *
     * @param  array<int, array>  $fields  可含 children 的字段树，与模型输出同构
     *
     * @throws BlueprintValidationException
     * @throws StageConflictException
     */
    public function updateForm(
        AiGenSession $session,
        string $columnKey,
        array $fields,
        ?string $title = null,
        bool $confirm = false,
        ?int $userId = null,
    ): AiGenBlueprint {
        if ($session->stage !== Stage::Fields) {
            throw StageConflictException::wrongStage($session->stage, Stage::Fields);
        }

        $current = $this->blueprints->latest($session);
        $column = $current->findColumn($columnKey);

        if (! $current->isFormColumn($columnKey)) {
            throw BlueprintValidationException::of(
                (new ValidationResult)->add(ValidationIssue::error(
                    'fields.unknown_form',
                    "栏目 {$columnKey} 不是一张表单。",
                    'columns',
                ))
            );
        }

        $interpreted = $this->interpret($columnKey, ['title' => $title ?? ($column['name'] ?? ''), 'fields' => $fields], $column);

        if (! $interpreted['validation']->passed()) {
            throw BlueprintValidationException::of($interpreted['validation']);
        }

        $forms = $current->forms();
        $forms[$columnKey] = $interpreted['value'];

        $failures = $current->get('field_failures', []);
        unset($failures[$columnKey]);

        $blueprint = $current->with('forms', $forms)->with('field_failures', $failures);

        $record = $this->blueprints->save($session, Stage::Fields, $blueprint, 'human', $userId);

        if ($confirm) {
            $this->confirm($session, $userId);
        }

        return $record;
    }

    /**
     * 确认字段阶段。所有表单都得有字段才能往下走 —— 空表单导进去就是个废节点。
     *
     * @throws StageConflictException
     */
    public function confirm(AiGenSession $session, ?int $userId = null): AiGenSession
    {
        $blueprint = $this->blueprints->latest($session);
        $missing = [];

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');

            if ($blueprint->fields($key) === []) {
                $missing[] = (string) ($column['name'] ?? $key);
            }
        }

        if ($missing !== []) {
            throw StageConflictException::formsWithoutFields($missing);
        }

        return $this->sessions->confirmStage($session, $userId);
    }

    // ---------- 内部 ----------

    /** 所有表单共用的一段：用户原话、附件里的表格数据、硬要求清单、记忆库偏好 */
    private function extraPrompt(string $memory, FieldsStageRequirements $requirements, string $formKey): string
    {
        $parts = array_filter([$memory, $requirements->prompt($formKey)], static fn (string $p): bool => $p !== '');

        return $parts === [] ? '' : "\n\n".implode("\n\n", $parts)."\n\n请只输出这一张表单的字段 JSON。";
    }

    /** @return array<string, mixed>|null 负责这张表单的专家（契约 30 · 2.8） */
    private function expertFor(AiGenSession $session, string $columnKey, Blueprint $blueprint): ?array
    {
        return class_exists(ExpertTeam::class) ? ExpertTeam::forForm($session, $columnKey, $blueprint) : null;
    }

    /** 把核对结果告诉用户。工作台才有对话，老向导没有地方说 */
    private function announce(AiGenSession $session, string $text): void
    {
        if ($text === '') {
            return;
        }

        $turn = TurnContext::current();

        if ($turn !== null) {
            $turn->say($text);
        } elseif ($session->isStudio()) {
            $this->sessions->recordMessage($session, Stage::Fields, 'system', $text);
        }
    }

    /**
     * @return array<string, array> columnKey => column
     */
    private function resolveTargets(Blueprint $blueprint, array $onlyColumnKeys): array
    {
        $wanted = $onlyColumnKeys === [] ? null : array_flip(array_map('strval', $onlyColumnKeys));
        $targets = [];

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');

            if ($key === '') {
                continue;
            }

            if ($wanted !== null && ! isset($wanted[$key])) {
                continue;
            }

            $targets[$key] = $column;
        }

        return $targets;
    }

    /**
     * @return array{value: array|null, validation: ValidationResult}
     */
    /** @return list<array<string, mixed>> 这家企业生效的、能在字段上机检的规则 */
    private function fieldRules(AiGenSession $session): array
    {
        return array_values(array_filter(
            app(\App\Domain\Rules\RuleService::class)->effective((int) $session->company_id),
            static fn (array $r): bool => in_array($r['type'], ['required_field', 'field_type', 'naming', 'forbidden'], true)
                && \App\Domain\Rules\RuleTypes::checkable($r),
        ));
    }

    /**
     * 给一张表单的解释结果叠上生成规则的机检。
     *
     * @param  array{value: mixed, validation: ValidationResult}  $outcome
     * @param  list<array<string, mixed>>  $rules
     * @param  array<string, int>  $tries
     * @return array{value: mixed, validation: ValidationResult}
     */
    private function withRules(string $key, array $outcome, array $column, array $rules, array &$tries): array
    {
        if ($rules === [] || ! is_array($outcome['value']) || ! $outcome['validation']->passed()) {
            return $outcome;
        }

        $violations = \App\Domain\Rules\RuleChecker::checkForm(
            $rules,
            $key,
            (string) ($column['name'] ?? $key),
            (string) ($column['node_type'] ?? 'form'),
            (array) ($outcome['value']['fieldSchema'] ?? []),
        );

        if ($violations === []) {
            return $outcome;
        }

        $tries[$key] = ($tries[$key] ?? 0) + 1;

        foreach ($violations as $v) {
            $message = '不符合生成规则「'.$v['rule_title'].'」：'.$v['message'];
            $outcome['validation']->add($tries[$key] === 1
                ? ValidationIssue::error('rule.violated', $message, 'forms.'.$key, '按这条生成规则修改字段（名称、类型照规则改，缺的字段补上），其余不变。')
                : ValidationIssue::warning('rule.violated', $message, 'forms.'.$key));
        }

        return $outcome;
    }

    private function interpret(string $columnKey, array $json, array $column): array
    {
        $validation = StageContracts::validateShape(Stage::Fields, $json);

        if (! $validation->passed()) {
            return ['value' => null, 'validation' => $validation];
        }

        $normalized = (new FieldNormalizer)->normalize($json['fields'], new FieldCodeGenerator);
        $fields = self::withoutPlaceholderChoices($normalized['fields'], $normalized['notes']);

        $validation->addNotes(array_map(
            static fn (array $note): array => $note + ['path' => 'forms.'.$columnKey],
            $normalized['notes'],
        ));

        $dataBearing = array_filter($fields, static fn (array $f): bool => FieldTypeVocabulary::isDataBearing((string) $f['type']));

        if (count($dataBearing) < self::MIN_FIELDS) {
            $validation->add(ValidationIssue::error(
                'fields.too_few',
                '表单「'.($column['name'] ?? $columnKey).'」只有 '.count($dataBearing).' 个可录入字段，不足以支撑业务。',
                'forms.'.$columnKey,
                '给出 8~25 个字段，涵盖该业务对象的标识、分类、金额/数量、责任人、时间与备注。',
            ));
        }

        if (count($fields) > self::SOFT_MAX_FIELDS) {
            $validation->add(ValidationIssue::warning(
                'fields.too_many',
                '表单「'.($column['name'] ?? $columnKey).'」有 '.count($fields).' 个字段，录入负担偏重，可在确认前删减。',
                'forms.'.$columnKey,
            ));
        }

        $title = trim((string) ($json['title'] ?? '')) ?: (string) ($column['name'] ?? $columnKey);

        return [
            'value' => FormDocumentFactory::make($title, $fields),
            'validation' => $validation,
        ];
    }

    /**
     * 复测 F16（HK16 · B-G1）：模型给的选择项没写选项（落成「选项1 / 选项2 / 选项3」占位，比如自动加的「审批级别」）——
     * 占位选项不能落地，后面的报表还会按它分组。这一项不建；别的项的公式 / 显示条件里用到它的才留着（交给预检提示）。
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  list<array<string, mixed>>  $notes
     * @return list<array<string, mixed>>
     */
    public static function withoutPlaceholderChoices(array $fields, array &$notes = []): array
    {
        $drop = [];
        foreach ($fields as $f) {
            if (FieldTypeVocabulary::supportsOptions((string) ($f['type'] ?? '')) && \App\Domain\Generation\Contract\FieldMutator::hasPlaceholderOptions($f)) {
                $drop[(string) $f['id']] = (string) ($f['label'] ?? '');
            }
        }
        if ($drop === []) {
            return $fields;
        }
        $kept = array_values(array_filter($fields, static fn (array $f): bool => ! isset($drop[(string) $f['id']])));
        $rest = json_encode(array_map(static fn (array $f): array => (array) ($f['specialSettings'] ?? []), $kept), JSON_UNESCAPED_UNICODE) ?: '';
        $out = [];
        foreach ($fields as $f) {
            $id = (string) $f['id'];
            if (isset($drop[$id]) && ! str_contains($rest, $id) && ! str_contains($rest, '['.$drop[$id].']')) {
                $notes[] = ['level' => 'info', 'code' => 'field.options.placeholder_dropped', 'message' => '选择型字段「'.$drop[$id].'」没有给出选项，不留「选项1 / 选项2」占位，这一项没建。'];

                continue;
            }
            $out[] = $f;
        }

        return $out;
    }

    /**
     * 知识包里这张表单的字段基线。
     *
     * 栏目 key 是生成时新造的，和知识包里的 key 对不上，所以 KnowledgePack
     * 先按 key 找、找不到再按表单名匹配。匹配不上就给空串，这张表单按通用方式生成。
     */
    private function baselineFieldsText(KnowledgePack $pack, string $columnKey, string $formName, ?Blueprint $blueprint = null): string
    {
        $fields = $pack->baselineFields($columnKey, $formName);

        if ($fields === []) {
            return '';
        }

        $lines = [];

        foreach ($fields as $field) {
            if ($blueprint !== null) {
                $field = self::asRelation($field, $pack, $blueprint);
            }
            $lines[] = self::baselineFieldLine($field, '- ');

            // 子表单的列缩进两格列在下面（质量专家的检验明细：标准值、上下限、实测值、单项判定）
            foreach (is_array($field['children'] ?? null) ? array_filter($field['children'], 'is_array') : [] as $child) {
                $lines[] = self::baselineFieldLine($child, '  - ');
            }
        }

        return implode("\n", $lines);
    }

    /**
     * F4（HK4 N6）：蓝本里标了 target_form_key 的引用字段（来料检验单的供应商、物料、抽样规则），
     * 那张表这一期在目录里，就按关联（select_data）交给模型，并写明指向哪张、选了带出什么；
     * 原来照 type=input_text 给，模型就做成手填文本，样本量 / Ac 也带不出来。那张表没建的，照旧文字填。
     */
    private static function asRelation(array $field, KnowledgePack $pack, Blueprint $blueprint): array
    {
        $packKey = (string) ($field['target_form_key'] ?? '');
        if ($packKey === '' || ($field['type'] ?? '') === 'select_data') {
            return $field;
        }

        $targetName = (string) ($field['target_form_name'] ?? (($pack->form($packKey) ?? [])['name'] ?? ''));
        $target = null;
        foreach ($blueprint->formColumns() as $column) {
            if ((string) ($column['key'] ?? '') === $packKey || FormConcept::same($column, ['name' => $targetName])) {
                $target = $column;

                break;
            }
        }
        if ($target === null) {
            return $field;
        }

        $field['type'] = 'select_data';
        $field['ref_name'] = (string) ($target['name'] ?? $targetName).'（key='.($target['key'] ?? $packKey).'）';

        $fill = [];
        $labels = array_column($pack->baselineFields($packKey, $targetName), 'label', 'code');
        foreach (is_array($field['fill'] ?? null) ? $field['fill'] : [] as $pair) {
            if (is_array($pair) && count($pair) === 2) {
                $from = (string) $pair[0];
                $fill[] = ($labels[$from] ?? $from).'（'.$from.'）→'.$pair[1];
            }
        }
        if ($fill !== []) {
            $field['ref_name'] .= '，选了后带出（写进 relation.fillMappings）：'.implode('、', $fill);
        }

        return $field;
    }

    /** 一个基线字段一行；知识包给了公式（按 [字段 code] 引用）就照抄给模型，判定、合计不让它现编 */
    private static function baselineFieldLine(array $field, string $bullet): string
    {
        $options = is_array($field['options'] ?? null) ? $field['options'] : [];
        $formula = trim((string) ($field['formula'] ?? ''));
        // select_data 指向哪张表单（项目管理专家用 ref_name 写表单名，模型据此在 siblings 里找到对应表单）
        $refName = trim((string) ($field['ref_name'] ?? ''));
        // 默认值（项目管理专家按手册给：选项标签、数字、「当前用户」「当前时间」），模型照抄成 default
        $default = is_scalar($field['default'] ?? null) ? trim((string) $field['default']) : '';

        return sprintf(
            '%s%s（code=%s，type=%s%s）%s%s%s%s',
            $bullet,
            $field['label'] ?? $field['code'] ?? '',
            $field['code'] ?? '',
            $field['type'] ?? 'input_text',
            ($field['required'] ?? false) ? '，必填' : '',
            $options === [] ? '' : '，选项：'.implode('/', $options),
            $default === '' ? '' : '，默认：'.$default,
            $formula === '' ? '' : '，公式：'.$formula,
            $refName === '' ? '' : '，指向表单：'.$refName,
        );
    }

    /** 让模型知道还有哪些表单存在，它才能正确地用 select_data 指过去 */
    private function siblingsText(Blueprint $blueprint, string $selfKey): string
    {
        $lines = [];

        foreach ($blueprint->formColumns() as $column) {
            $key = (string) ($column['key'] ?? '');

            if ($key === '' || $key === $selfKey) {
                continue;
            }

            $lines[] = '- '.$key.'：'.(string) ($column['name'] ?? '');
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
