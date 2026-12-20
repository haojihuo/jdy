<?php

namespace App\Domain\Expert;

/**
 * 专家知识包。
 *
 * 这是专家这一层唯一对生成链路暴露的东西：一份说清「这个行业该长什么样」的
 * 结构化数据。它同时是三样东西的载体 ——
 *
 *  1. 目录蓝本：有哪些模块、每个模块该有哪些表单；
 *  2. 字段基线：每张表单至少该有哪些字段（模型可以加，不能删）；
 *  3. 完整度标尺：少了什么就算没做完，也是自动补齐的依据。
 *
 * 之所以包成一个值对象而不是到处传裸数组：各阶段取的是不同切片（澄清只要
 * 模块名和问题库，字段阶段只要某一张表单的基线），把切片逻辑集中在这里，
 * 提示词那边就不必各自写一遍解析。
 *
 * 形状容错做得比较松：知识包有一半来自模型抽取，字段缺失是常态，缺了就当
 * 没有，不抛异常 —— 一份不完美的知识包也远胜于没有。
 */
class KnowledgePack
{
    /** 模块重要程度。core 必出，recommended 默认出，optional 看澄清答案 */
    public const PRIORITY_CORE = 'core';

    public const PRIORITY_RECOMMENDED = 'recommended';

    public const PRIORITY_OPTIONAL = 'optional';

    /** @param array<string, mixed> $data */
    private function __construct(private readonly array $data) {}

    /** @param array<string, mixed>|null $data */
    public static function fromArray(?array $data): self
    {
        return new self($data ?? []);
    }

    public static function empty(): self
    {
        return new self([]);
    }

    public function isEmpty(): bool
    {
        return $this->modules() === [];
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->data;
    }

    // ---------- 模块 ----------

    /** @return array<int, array<string, mixed>> */
    public function modules(): array
    {
        $modules = $this->data['modules'] ?? [];

        return is_array($modules) ? array_values(array_filter($modules, 'is_array')) : [];
    }

    /** @return array<string, mixed>|null */
    public function module(string $key): ?array
    {
        foreach ($this->modules() as $module) {
            if ((string) ($module['key'] ?? '') === $key) {
                return $module;
            }
        }

        return null;
    }

    /**
     * 这一轮该展开哪些模块。
     *
     * core 无条件出；recommended 默认出，但用户在澄清里明确说不要就不出；
     * optional 反过来，默认不出，用户点名要才出。判断依据是澄清答案里出现过
     * 的选项 key —— 知识包的问题选项与模块 key 是同一套命名，所以直接比对。
     *
     * @param  array<int, string>  $answeredKeys  澄清答案里所有被选中的选项 key
     * @return array<int, array<string, mixed>>
     */
    public function modulesToBuild(array $answeredKeys): array
    {
        $answered = array_flip($answeredKeys);

        return array_values(array_filter($this->modules(), static function (array $module) use ($answered): bool {
            $key = (string) ($module['key'] ?? '');
            $priority = (string) ($module['priority'] ?? self::PRIORITY_RECOMMENDED);

            return match ($priority) {
                self::PRIORITY_CORE => true,
                self::PRIORITY_OPTIONAL => isset($answered[$key]),
                // recommended：只有在「有人明确排除它」时才不出。目前没有
                // 「排除」这种答案形态，所以等价于默认出
                default => true,
            };
        }));
    }

    // ---------- 表单 ----------

    /** @return array<int, array<string, mixed>> 摊平后的全部表单基线 */
    public function forms(): array
    {
        $forms = [];

        foreach ($this->modules() as $module) {
            foreach ($this->moduleForms($module) as $form) {
                $form['__moduleKey'] = (string) ($module['key'] ?? '');
                $form['__moduleName'] = (string) ($module['name'] ?? '');
                $forms[] = $form;
            }
        }

        return $forms;
    }

    /**
     * @param  array<string, mixed>  $module
     * @return array<int, array<string, mixed>>
     */
    public function moduleForms(array $module): array
    {
        $forms = $module['forms'] ?? [];

        return is_array($forms) ? array_values(array_filter($forms, 'is_array')) : [];
    }

    /** @return array<string, mixed>|null */
    public function form(string $formKey): ?array
    {
        foreach ($this->forms() as $form) {
            if ((string) ($form['key'] ?? '') === $formKey) {
                return $form;
            }
        }

        return null;
    }

    /**
     * 按 key 找，找不到退回按名称找。
     *
     * 目录阶段模型可能没有原样沿用基线里的 key（它被允许增删表单），
     * 但名字通常是照抄的，靠名字还能把蓝本接上。
     *
     * @return array<string, mixed>|null
     */
    public function formByKeyOrName(string $formKey, string $formName = ''): ?array
    {
        $form = $this->form($formKey);

        if ($form !== null || $formName === '') {
            return $form;
        }

        foreach ($this->forms() as $candidate) {
            if ((string) ($candidate['name'] ?? '') === $formName) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * 某张表单的字段基线。
     *
     * @return array<int, array<string, mixed>>
     */
    public function baselineFields(string $formKey, string $formName = ''): array
    {
        $form = $this->formByKeyOrName($formKey, $formName);

        $fields = $form['fields'] ?? [];

        return is_array($fields) ? array_values(array_filter($fields, 'is_array')) : [];
    }

    // ---------- 追问 ----------

    /** @return array<int, array<string, mixed>> */
    public function questions(): array
    {
        $questions = $this->data['questions'] ?? [];

        return is_array($questions) ? array_values(array_filter($questions, 'is_array')) : [];
    }

    /**
     * 还没问过的问题。
     *
     * 多轮追问要靠它收敛：每一轮都把已答的排掉，问题库见底了就不必再问，
     * 这比让模型自己判断「还有什么要问的」稳定得多。
     *
     * @param  array<string, mixed>  $answers  已有答案，questionKey => 选项
     * @return array<int, array<string, mixed>>
     */
    public function unansweredQuestions(array $answers): array
    {
        return array_values(array_filter(
            $this->questions(),
            static fn (array $q): bool => ! array_key_exists((string) ($q['key'] ?? ''), $answers),
        ));
    }

    /**
     * 问题库里的推荐答案，整理成可以直接落库的答案表。
     *
     * 「全部采用推荐」就是拿这个结果覆盖一遍。只取还没答过的，用户已经手选
     * 过的不该被推荐值盖掉。
     *
     * @param  array<string, mixed>  $answers
     * @return array<string, array<int, string>>
     */
    public function recommendedAnswers(array $answers = []): array
    {
        $result = [];

        foreach ($this->unansweredQuestions($answers) as $question) {
            $key = (string) ($question['key'] ?? '');
            $recommended = $question['recommended'] ?? null;

            if ($key === '' || $recommended === null) {
                continue;
            }

            $result[$key] = array_values(array_map('strval', is_array($recommended) ? $recommended : [$recommended]));
        }

        return $result;
    }

    // ---------- 打印版式 ----------

    /**
     * 专家自带的打印版式库。
     *
     * 内置的五个骨架是通用形状（单据、台账、标签），碰到行业里有法定版式的
     * 东西就不够用了 —— 风险告知卡是三列固定版式、协议是条款正文、双控台账
     * 的表头是两级的。这些版式属于行业知识，跟模块清单、字段基线是一类东西，
     * 所以长在知识包里而不是硬编码进代码。
     *
     * 形状和 PatternCatalog 的骨架完全一致，它们会合并成同一份菜单给模型选。
     *
     * @return array<string, array<string, mixed>> code => pattern
     */
    public function printTemplates(): array
    {
        $templates = $this->data['print_templates'] ?? [];

        if (! is_array($templates)) {
            return [];
        }

        $indexed = [];

        foreach ($templates as $template) {
            $code = is_array($template) ? trim((string) ($template['code'] ?? '')) : '';

            if ($code === '' || ! is_array($template['skeleton'] ?? null)) {
                continue;
            }

            $indexed[$code] = $template;
        }

        return $indexed;
    }

    // ---------- 数据流版式 ----------

    /**
     * 专家自带的核心报表 / 预警版式。
     *
     * 和打印版式同一个道理：「隐患闭环率怎么算」「证书提前多少天预警」是行业知识，
     * 不是模型该现编的东西 —— 现编出来的指标口径每次都不一样，也没法拿去和标准对。
     * 所以这里给死结构（数据源、节点链、公式、调度），生成时只做一件事：
     * 把 slot 映射到这套系统里真实存在的字段。
     *
     * priority 数字越小越先做，额度不够时从后面截断。
     *
     * @return array<string, array<string, mixed>> code => definition
     */
    public function dataFlows(): array
    {
        $flows = $this->data['data_flows'] ?? [];

        if (! is_array($flows)) {
            return [];
        }

        $indexed = [];

        foreach ($flows as $flow) {
            $code = is_array($flow) ? trim((string) ($flow['code'] ?? '')) : '';

            if ($code === '' || ! is_array($flow['source'] ?? null) || ! is_array($flow['steps'] ?? null)) {
                continue;
            }

            $indexed[$code] = $flow;
        }

        uasort($indexed, static fn (array $a, array $b): int => ((int) ($a['priority'] ?? 999)) <=> ((int) ($b['priority'] ?? 999)));

        return $indexed;
    }

    // ---------- 完整度 ----------

    /** @return array<int, array<string, mixed>> */
    public function completenessRules(): array
    {
        $rules = $this->data['completeness_rules'] ?? [];

        return is_array($rules) ? array_values(array_filter($rules, 'is_array')) : [];
    }

    /** @return array<int, array<string, mixed>> */
    public function glossary(): array
    {
        $glossary = $this->data['glossary'] ?? [];

        return is_array($glossary) ? array_values(array_filter($glossary, 'is_array')) : [];
    }

    /**
     * 几位专家共用的表单（只有多专家合并出来的包才有，见 TeamPackComposer）。
     *
     * @return array<int, array{key: string, name: string, expert_id: int, module: string, used_by: array<int, array{expert_id: int, module: string}>, aliases: array<int, string>}>
     */
    public function sharedForms(): array
    {
        $shared = $this->data['shared_forms'] ?? [];

        return is_array($shared) ? array_values(array_filter($shared, 'is_array')) : [];
    }

    // ---------- 统计 ----------

    /** @return array{modules: int, forms: int, fields: int, questions: int, rules: int, print_templates: int, data_flows: int} */
    public function stats(): array
    {
        $fields = 0;

        foreach ($this->forms() as $form) {
            $fields += count(is_array($form['fields'] ?? null) ? $form['fields'] : []);
        }

        return [
            'modules' => count($this->modules()),
            'forms' => count($this->forms()),
            'fields' => $fields,
            'questions' => count($this->questions()),
            'rules' => count($this->completenessRules()),
            'print_templates' => count($this->printTemplates()),
            'data_flows' => count($this->dataFlows()),
        ];
    }
}
