<?php

namespace App\Domain\Generation\Contract;

/**
 * 把模型产出的字段树规范化成平台要存的扁平 fieldSchema（PersistedFieldSchema[]）。
 *
 * 三件事最关键：
 *  1. 模型输出「嵌套 children」的树（对模型更自然），平台存「扁平数组 + parentId」，
 *     这里负责摊平。order 必须是整个数组内的全局序号 —— 设计器 inflateFields()
 *     是按 order 全局排序后再按 parentId 组树的，每个父节点各自从 1 开始编号会串行。
 *  2. code 由 FieldCodeGenerator 统一生成，模型给的 key 只是建议值。
 *  3. 跨表单关联（select_data）此刻只能记下语义引用，真实的 sourceColumnId 与
 *     mappingRules 里的字段 id 要等 relations / 导入阶段回填。
 *
 * 规范化过程中被丢弃或纠正的内容都记在 notes 里展示给用户，而不是悄悄改掉。
 */
class FieldNormalizer
{
    /** 设计器 FieldSpan 的全部取值 */
    private const SPANS = ['1/4', '1/3', '1/2', '2/3', '3/4', 'full'];

    private const SUBFORM_WIDTHS = ['half', 'standard', 'double'];

    /** @var array<int, array{level: string, code: string, message: string}> */
    private array $notes = [];

    private int $order = 0;

    private int $idSeq = 0;

    /** @var array<string, string> 字段 id => 模型写的原始公式 */
    private array $formulas = [];

    /** @var array<string, string> 字段 id => 模型给的原始 key，公式按 key 引用字段 */
    private array $rawKeys = [];

    /** @var array<string, array<string, string>> 字段 id => [模型给的选项 key / value => 标题]（W3：公式里照 key 比较时换成标题） */
    private array $optionAliases = [];

    /**
     * @param  array<int, array>  $aiFields  模型产出的字段（可含 children）
     * @return array{fields: array<int, array>, notes: array<int, array>}
     */
    public function normalize(array $aiFields, ?FieldCodeGenerator $codes = null): array
    {
        $this->notes = [];
        $this->order = 0;
        $this->idSeq = 0;
        $this->formulas = [];
        $this->rawKeys = [];
        $this->optionAliases = [];

        $codes ??= new FieldCodeGenerator;
        $flat = [];

        // F4（HK4 N4）：「超差项数 = COUNT(判定列)」数的是全部行 —— 改成明细里加 0/1 标记列再 SUM
        $aiFields = CountWhere::fix($aiFields, $this->notes);

        $this->walk($aiFields, null, $codes, $flat, 0);

        // 公式得等整张表都摊平了再翻译：「金额合计」完全可以写在明细子表前面，
        // 走到它的时候被引用的那些列还不存在
        foreach ((new FormulaNormalizer)->apply($flat, $this->formulas, $this->rawKeys, $this->optionAliases) as $note) {
            $this->notes[] = $note;
        }

        return ['fields' => $flat, 'notes' => $this->notes];
    }

    /**
     * @param  array<int, array>  $nodes
     * @param  array<int, array>  $flat
     */
    private function walk(array $nodes, ?string $parentId, FieldCodeGenerator $codes, array &$flat, int $depth): void
    {
        foreach ($nodes as $node) {
            if (! is_array($node)) {
                continue;
            }

            $rawType = $node['type'] ?? null;
            $type = FieldTypeVocabulary::normalize(is_string($rawType) ? $rawType : null);
            $label = $this->stringOr($node['label'] ?? null, '');

            if ($type === null) {
                // 布局噪音静默丢弃；真正没见过的类型要提示出来，说明提示词或模型有问题
                if (FieldTypeVocabulary::isKnownDropped(is_string($rawType) ? $rawType : null)) {
                    $this->note('info', 'field.type.dropped', "已忽略布局型字段「{$label}」（type={$rawType}）。");
                } else {
                    $this->note('warning', 'field.type.unknown', "字段「{$label}」的类型 {$rawType} 不在设计器支持范围内，已丢弃。");
                }

                continue;
            }

            // 子表单里不能再放子表单/标签页/查询，否则设计器渲染会错乱
            if ($parentId !== null && ! FieldTypeVocabulary::canBeSubformChild($type)) {
                $this->note('warning', 'field.type.illegal_child', "字段「{$label}」的类型 {$type} 不能作为子表单字段，已丢弃。");

                continue;
            }

            $id = $this->nextId();
            $span = $this->resolveSpan($node, $type);
            $rawKey = $this->stringOr($node['key'] ?? $node['code'] ?? null, '');

            if ($rawKey !== '') {
                $this->rawKeys[$id] = $rawKey;
            }

            $formula = $this->stringOr($node['formula'] ?? null, '');

            if ($formula !== '') {
                $this->formulas[$id] = $formula;
            }

            // 选项的 key / value 只在这一刻还看得到（规整后只留标题）：记下来给公式翻译用
            foreach (is_array($node['options'] ?? null) ? $node['options'] : [] as $option) {
                if (! is_array($option)) {
                    continue;
                }
                $optionLabel = trim((string) ($option['label'] ?? $option['text'] ?? $option['name'] ?? ''));
                foreach (['key', 'value', 'code', 'id'] as $aliasKey) {
                    $alias = is_scalar($option[$aliasKey] ?? null) ? trim((string) $option[$aliasKey]) : '';
                    if ($optionLabel !== '' && $alias !== '' && $alias !== $optionLabel) {
                        $this->optionAliases[$id][$alias] = mb_substr($optionLabel, 0, 60);
                    }
                }
            }

            $flat[] = [
                'id' => $id,
                'parentId' => $parentId,
                'order' => ++$this->order,
                'code' => $codes->generate($rawKey, $label, $type),
                'label' => $label !== '' ? $label : FieldTypeVocabulary::label($type),
                'type' => $type,
                'typeLabel' => FieldTypeVocabulary::label($type),
                'layoutSpan' => $span,
                'effectiveSpan' => $span,
                'layoutSpanCustomized' => false,
                'required' => (bool) ($node['required'] ?? false),
                'readonly' => (bool) ($node['readonly'] ?? false),
                'visible' => (bool) ($node['visible'] ?? true),
                'description' => $this->stringOr($node['description'] ?? null, ''),
                'subformWidth' => $this->resolveSubformWidth($node),
                'tabId' => null,
                'specialSettings' => $this->buildSpecialSettings($type, $node, $label, is_string($rawType) ? $rawType : ''),
            ];

            $children = $node['children'] ?? null;

            if (is_array($children) && $children !== []) {
                if ($type !== 'subform') {
                    $this->note('info', 'field.children.flattened', "字段「{$label}」不是子表单但带了子字段，已提升为同级字段。");
                    $this->walk($children, $parentId, $codes, $flat, $depth + 1);
                } elseif ($depth >= 1) {
                    $this->note('warning', 'field.subform.nested', "子表单「{$label}」中又出现了子表单，已忽略其子字段。");
                } else {
                    $this->walk($children, $id, $codes, $flat, $depth + 1);
                }
            } elseif ($type === 'subform') {
                $this->note('warning', 'field.subform.empty', "子表单「{$label}」没有任何子字段，导入后需要手工补充。");
            }
        }
    }

    /**
     * @param  string  $rawType  模型给的原始类型名。number 会吞掉 money / percent 这类
     *                           语义，所以要把原始名字带进来当格式提示。
     */
    private function buildSpecialSettings(string $type, array $node, string $label, string $rawType = ''): array
    {
        $settings = FieldDefaults::for($type);

        if (FieldTypeVocabulary::supportsOptions($type)) {
            $options = $this->normalizeOptions($node['options'] ?? null);

            if ($options === []) {
                // 保留设计器自带的 选项1/2/3 占位，用户在确认页能一眼看出这里要改
                $this->note('warning', 'field.options.empty', "选择型字段「{$label}」没有给出选项，已保留占位选项待确认。");
            } else {
                $settings['options'] = $options;

                // 程序按 options_from 从附件里取来的选项，记下出处（发布时会剥掉）。模型写的同名键在取值那一步已经清掉
                if (is_array($node['__optionsFrom'] ?? null)) {
                    $settings['__optionsFrom'] = $node['__optionsFrom'];
                }
            }
        }

        if ($type === 'number') {
            // 模型常用 money/amount 当类型名，归一成 number 后要靠原始名字找回金额语义
            $settings = FieldMutator::numberSettings($settings, strtolower($this->stringOr(
                $node['semantic'] ?? $node['format'] ?? null,
                strtolower($rawType),
            )), $node['precision'] ?? null);
        }

        if ($type === 'date_time') {
            $format = $this->stringOr($node['format'] ?? null, '');

            if ($format !== '') {
                $settings['format'] = FieldMutator::dateFormat($format);
            }
        }

        if ($type === 'input_text' && is_numeric($node['maxLength'] ?? null)) {
            $settings['maxLength'] = max(1, min(2000, (int) $node['maxLength']));
        }

        // 语音输入（说话转文字）：和表单设计器里的开关同一个键 specialSettings.voiceInput，只有单行、多行文本能开
        $voice = $this->voiceInputWanted($node);

        if ($voice !== null) {
            if (in_array($type, ['input_text', 'textarea'], true)) {
                $settings['voiceInput'] = $voice;
            } elseif ($voice) {
                $this->note('warning', 'field.voice_input.type', "「{$label}」是".FieldTypeVocabulary::label($type).'，语音输入只能给单行文字、多行文字的项开，这一项没有开。');
            }
        }

        if ($type === 'serial_number') {
            $rules = $this->normalizeSerialRules($node['serialRules'] ?? $node['rules'] ?? null);

            if ($rules !== []) {
                $settings['rules'] = $rules;
            }
        }

        if ($type === 'select_data') {
            $settings = $this->buildRelationSettings($settings, $node, $label);
        }

        $default = $node['default'] ?? $node['defaultValue'] ?? null;

        if ($default !== null && $default !== '' && $default !== []) {
            $field = FieldMutator::withDefault(['type' => $type, 'label' => $label, 'specialSettings' => $settings], $default);

            if ($field === null) {
                $this->note('info', 'field.default.ignored', "字段「{$label}」的默认值用不上（不在选项里或格式不对），已忽略。");
            } else {
                $settings = $field['specialSettings'];
            }
        }

        return $settings;
    }

    /** 模型要不要给这一项开语音输入：认 voiceInput 及常见别名、specialSettings.voiceInput；没提就是 null */
    private function voiceInputWanted(array $node): ?bool
    {
        $special = is_array($node['specialSettings'] ?? null) ? $node['specialSettings'] : [];

        foreach ([$node['voiceInput'] ?? null, $node['voice_input'] ?? null, $node['voice'] ?? null, $node['speechInput'] ?? null, $node['语音输入'] ?? null, $special['voiceInput'] ?? null] as $raw) {
            if ($raw === null || $raw === '') {
                continue;
            }

            return is_bool($raw) ? $raw : (filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? in_array($raw, ['开', '开启', '打开', '是'], true));
        }

        return null;
    }

    /**
     * select_data 的关联配置。
     *
     * 真实的 sourceColumnId / sourceSystemId / sourceDefinitionId 是导入建出栏目
     * 与表单定义之后才存在的数字 ID，mappingRules 里的两端又都是字段 id；此刻能
     * 确定的只有「目标表单的蓝图 key」和「字段的语义名」，所以先存成 __ 前缀的
     * 中间态，由 relations 阶段翻字段 id、导入阶段翻栏目 id。
     */
    private function buildRelationSettings(array $settings, array $node, string $label): array
    {
        $relation = is_array($node['relation'] ?? null) ? $node['relation'] : [];
        $targetKey = $this->stringOr($relation['targetFormKey'] ?? $node['targetFormKey'] ?? null, '');

        if ($targetKey === '') {
            $this->note('warning', 'field.select_data.no_target', "关联字段「{$label}」没有指明目标表单，导入后需要手工选择数据源。");

            return $settings;
        }

        $settings['__targetFormKey'] = $targetKey;

        $display = $relation['displayFields'] ?? null;

        if (is_array($display)) {
            $labels = array_values(array_unique(array_filter(
                array_map(fn ($v): string => is_string($v) ? trim($v) : '', $display),
                fn (string $v): bool => $v !== '',
            )));

            if ($labels !== []) {
                $settings['selectedDisplayFields'] = $labels;
                $settings['displayFieldsText'] = implode("\n", $labels);
            }
        }

        $mappings = $relation['fillMappings'] ?? $relation['mappings'] ?? null;

        if (is_array($mappings) && $mappings !== []) {
            $rules = [];

            foreach ($mappings as $rule) {
                if (! is_array($rule)) {
                    continue;
                }

                $from = $this->stringOr($rule['from'] ?? $rule['fromFieldKey'] ?? $rule['sourceKey'] ?? null, '');
                $to = $this->stringOr($rule['to'] ?? $rule['toFieldKey'] ?? $rule['targetKey'] ?? null, '');

                if ($from !== '' && $to !== '') {
                    $rules[] = ['from' => $from, 'to' => $to];
                }
            }

            if ($rules !== []) {
                $settings['__mappingRules'] = $rules;
            }
        }

        return $settings;
    }

    /**
     * 选项统一成设计器的 {label, color}。
     *
     * 设计器里选项的取值就是 label 本身，没有独立的 value 字段 —— 模型给了 value
     * 也只能丢掉，否则会让人误以为改 label 不影响存量数据。
     *
     * @return array<int, array{label: string, color: string}>
     */
    private function normalizeOptions(mixed $options): array
    {
        if (! is_array($options)) {
            return [];
        }

        $result = [];
        $seen = [];

        foreach ($options as $option) {
            if (is_string($option) || is_numeric($option)) {
                $optionLabel = trim((string) $option);
                $color = null;
            } elseif (is_array($option)) {
                $optionLabel = trim($this->stringOr($option['label'] ?? $option['text'] ?? $option['name'] ?? $option['value'] ?? null, ''));
                $color = is_string($option['color'] ?? null) && $option['color'] !== '' ? $option['color'] : null;
            } else {
                continue;
            }

            if ($optionLabel === '' || isset($seen[$optionLabel])) {
                continue;
            }

            $seen[$optionLabel] = true;

            $result[] = [
                'label' => mb_substr($optionLabel, 0, 60),
                'color' => $color ?? FieldDefaults::OPTION_PALETTE[count($result) % count(FieldDefaults::OPTION_PALETTE)],
            ];
        }

        return $result;
    }

    /** 流水号规则：只接受 counter / date / literal 三种 */
    private function normalizeSerialRules(mixed $rules): array
    {
        if (! is_array($rules)) {
            return [];
        }

        $result = [];

        foreach ($rules as $index => $rule) {
            if (! is_array($rule)) {
                continue;
            }

            $type = strtolower($this->stringOr($rule['type'] ?? null, ''));
            $id = 'rule_'.$index.'_'.substr(bin2hex(random_bytes(3)), 0, 6);

            if ($type === 'counter') {
                $result[] = [
                    'id' => $id,
                    'type' => 'counter',
                    'digits' => max(1, min(12, (int) ($rule['digits'] ?? 5))),
                    'fixedDigits' => (bool) ($rule['fixedDigits'] ?? true),
                    'resetCycle' => in_array($rule['resetCycle'] ?? 'none', ['none', 'day', 'month', 'year'], true)
                        ? $rule['resetCycle']
                        : 'none',
                    'initialValue' => max(0, (int) ($rule['initialValue'] ?? 1)),
                ];
            } elseif ($type === 'date') {
                $preset = $this->stringOr($rule['preset'] ?? null, 'yyyyMMdd');
                $result[] = [
                    'id' => $id,
                    'type' => 'date',
                    'formatMode' => 'preset',
                    'preset' => in_array($preset, ['yyyy', 'yyyyMM', 'yyyyMMdd'], true) ? $preset : 'yyyyMMdd',
                ];
            } elseif ($type === 'literal') {
                $value = $this->stringOr($rule['value'] ?? null, '');

                if ($value !== '') {
                    $result[] = ['id' => $id, 'type' => 'literal', 'value' => $value];
                }
            }
        }

        return $result;
    }

    private function resolveSpan(array $node, string $type): string
    {
        $span = $this->stringOr($node['span'] ?? $node['layoutSpan'] ?? null, '');

        return in_array($span, self::SPANS, true) ? $span : FieldTypeVocabulary::defaultSpan($type);
    }

    private function resolveSubformWidth(array $node): string
    {
        $width = $this->stringOr($node['subformWidth'] ?? null, '');

        return in_array($width, self::SUBFORM_WIDTHS, true) ? $width : 'standard';
    }

    /**
     * 字段 id 只要求表单内唯一。
     *
     * 刻意不用设计器的 field_{timestamp}_{rand} 风格：那个前缀和设计器分配的
     * code（field_1、field_2……）长得太像，排查问题时容易把 id 和 code 看混。
     */
    private function nextId(): string
    {
        return 'fld_'.(++$this->idSeq);
    }

    private function stringOr(mixed $value, string $fallback): string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : $fallback;
    }

    private function note(string $level, string $code, string $message): void
    {
        $this->notes[] = ['level' => $level, 'code' => $code, 'message' => $message];
    }
}
