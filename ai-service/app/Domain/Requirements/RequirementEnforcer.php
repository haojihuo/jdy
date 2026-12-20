<?php

namespace App\Domain\Requirements;

use App\Domain\Generation\Contract\FieldMutator;
use App\Domain\Generation\Contract\FieldTypeVocabulary;
use App\Domain\Generation\Modify\PatchRejectedException;

/**
 * 拿用户的硬要求去核对字段，算出「差在哪、该怎么改、改完怎么跟用户说」。
 *
 * 不调模型、不落库、不抛异常：生成（FieldsStageRequirements）和对话修改（ModifyRequirements）共用同一套判断，
 * 两条路不会出现「生成时算下拉、修改时不算」的口径差。
 */
final class RequirementEnforcer
{
    /** 每种说法收哪些控件；第一个是程序改的时候用的 */
    private const ACCEPTS = [
        // 说「下拉 / 只能选」，5 个以内平铺的单选也算对（方案 4.2）；程序代改时仍用下拉
        'select' => ['select', 'radio'],
        'multi_select' => ['multi_select'],
        'radio' => ['radio'],
        'checkbox' => ['checkbox'],
        'multi' => ['multi_select', 'checkbox'],
        'date' => ['date_time'],
        'datetime' => ['date_time'],
        'date_range' => ['date_range'],
        'money' => ['number'],
        'percent' => ['number'],
        'number' => ['number'],
        'image' => ['image_upload'],
        'attachment' => ['attachment'],
        'member' => ['member_picker'],
        'member_multi' => ['member_multi'],
        'department' => ['department_picker'],
        'department_multi' => ['department_multi'],
        'serial' => ['serial_number'],
        'textarea' => ['textarea', 'rich_text'],
        'text' => ['input_text', 'textarea'],
        'relation' => ['select_data'],
    ];

    /** 给用户看的叫法 */
    private const NAMES = [
        'select' => '下拉', 'multi_select' => '下拉多选', 'radio' => '单选', 'checkbox' => '复选框',
        'number' => '数字', 'date_time' => '日期', 'date_range' => '日期范围', 'image_upload' => '图片上传', 'attachment' => '附件上传',
        'member_picker' => '选人员', 'member_multi' => '选多个人员', 'department_picker' => '选部门', 'department_multi' => '选多个部门',
        'serial_number' => '自动编号', 'textarea' => '多行文本', 'input_text' => '单行文本', 'rich_text' => '富文本', 'select_data' => '关联选择',
        'query' => '查询', 'subform' => '明细子表',
    ];

    /**
     * @param  list<array<string, mixed>>  $tables  AttachmentTables::forSession
     * @param  array<string, array{name: string, fields: array<int, array>}>  $forms  系统里的表单（关联目标、基础资料表复用）
     */
    public function __construct(private readonly array $tables, private readonly array $forms) {}

    /**
     * 这条要求对上表单里的哪些字段。
     *
     * @param  array<int, array<string, mixed>>  $fields
     * @return list<int> 下标
     */
    public static function match(array $item, array $fields): array
    {
        if ($item['field'] === '') {
            return [];
        }

        $names = [];

        foreach ($fields as $i => $field) {
            if (FieldTypeVocabulary::isDataBearing((string) ($field['type'] ?? '')) || ($field['type'] ?? '') === 'subform') {
                $names[$i] = (string) ($field['label'] ?? '');
            }
        }

        return array_map('intval', Names::best($item['field'], $names)['keys']);
    }

    /** 用户点名的表单是不是这一张 */
    public static function formMatches(array $item, string $formName): bool
    {
        return $item['form'] !== null && Names::score(self::formCore($item['form']), self::formCore($formName)) >= 1;
    }

    /**
     * 核对一条要求和一个字段。
     *
     * @return array{
     *     errors: list<string>, set: array<string, mixed>, base: array<string, mixed>|null,
     *     missing: list<string>, line: string
     * }  errors = 控件不对，值得让模型重做一次；set = 程序直接改对要写的属性；base = 需要的基础资料表
     */
    public function judge(array $item, array $field, string $selfKey = ''): array
    {
        $label = (string) ($field['label'] ?? $item['field']);
        $type = (string) ($field['type'] ?? '');
        $control = $item['control'];
        $out = ['errors' => [], 'set' => [], 'base' => null, 'missing' => [], 'line' => ''];

        if ($type === 'subform') {
            if ($control !== null && $control !== 'relation') {
                $out['missing'][] = '「'.$label.'」是明细子表，不能直接变成别的控件；要改的是里面哪一列，请告诉我。';
            }

            return $out;
        }

        // 复测 F14（HK14 · N1）：选项值是原话碎片（「一项「故障照片」）时一个都不用，照实说；
        // 名字一看就是照片 / 时长（小时）这类的，没说控件也没给可用的选项，按名字定控件，不做成下拉
        $fragments = array_values(array_filter((array) $item['options'], static fn ($o): bool => RequirementParser::fragmentOption((string) $o)));

        if ($fragments !== []) {
            $item['options'] = [];
            $item['append'] = false;
            $out['missing'][] = '「'.$label.'」的选项没认准（原话里切出了「'.implode('」「', array_slice($fragments, 0, 3)).'」这样的碎片），没有用；要哪些选项请直接告诉我。';
        }
        if ($control === null && $item['options'] === [] && $item['source'] === null && FieldTypeVocabulary::supportsOptions($type)) {
            $control = RequirementParser::kindByName($label, true) ?? RequirementParser::kindByName((string) $item['field'], true);
            $item['control'] = $control;
        }

        // 1. 选项从哪来
        $hit = $this->source($item, $label, $field, $out['missing']);
        $wanted = $hit['values'] ?? $item['options'];
        $choice = RequirementParser::isChoice($control);

        // 2. 该是什么控件
        $want = match (true) {
            $hit !== null && $hit['count'] > AttachmentTables::MAX_OPTIONS => ['select_data'],
            $control !== null => self::ACCEPTS[$control] ?? [$type],
            $wanted !== [] => FieldTypeVocabulary::supportsOptions($type) ? [$type] : ['select'],
            $item['default'] === FieldMutator::NOW => ['date_time'],
            $item['default'] === FieldMutator::ME => ['member_picker'],
            $item['default'] === FieldMutator::DEPT => ['department_picker'],
            default => [$type],
        };

        // 「部门做成下拉」没说选项从哪来：选部门控件本来就是下拉选公司里的部门，比一份写死的名单更对
        if ($choice && $wanted === [] && $item['source'] === null) {
            $guess = TypeGuess::guess($label, [], 0, 0);
            $multi = in_array($control, ['multi', 'multi_select', 'checkbox'], true);
            $native = match ($guess) {
                TypeGuess::DEPARTMENT => $multi ? 'department_multi' : 'department_picker',
                TypeGuess::MEMBER => $multi ? 'member_multi' : 'member_picker',
                default => null,
            };

            if ($native !== null) {
                $want = $type === $native || ! FieldTypeVocabulary::supportsOptions($type) || FieldMutator::hasPlaceholderOptions($field) ? [$native] : $want;
            }
        }

        $next = in_array($type, $want, true) ? $type : $want[0];

        if ($next !== $type) {
            if (($field['parentId'] ?? null) !== null && ! FieldTypeVocabulary::canBeSubformChild($next)) {
                $out['missing'][] = '「'.$label.'」在明细子表里，子表里放不了'.(self::NAMES[$next] ?? $next).'。';

                return $out;
            }

            $out['set']['type'] = $next;

            if ($next !== 'select_data' || $control === 'relation') {
                $out['errors'][] = '用户要求字段「'.$label.'」用'.(self::NAMES[$next] ?? $next).'（type='.$next.'），现在是 '.($type !== '' ? $type : '空').'。';
            }
        }

        // 3. 选项
        $options = FieldMutator::optionLabels($field);

        if ($next === 'select_data' && $hit !== null) {
            [$out['base'], $key] = $this->baseForm($hit, $item['field'] !== '' ? $item['field'] : $label, $selfKey);

            if (($field['specialSettings']['__targetFormKey'] ?? '') !== $key || $next !== $type) {
                $out['set']['relation'] = ['targetFormKey' => $key, 'displayFields' => [$hit['column']]];
            }
        } elseif (FieldTypeVocabulary::supportsOptions($next)) {
            if ($wanted !== []) {
                $final = $item['append'] && ! FieldMutator::hasPlaceholderOptions($field) ? array_values(array_unique([...$options, ...$wanted])) : $wanted;

                if ($options !== $final) {
                    $out['set']['options'] = $final;
                }
                if ($hit !== null && ($options !== $final || ($field['specialSettings']['__optionsFrom']['column'] ?? null) !== $hit['column'])) {
                    $out['set']['options'] = $final;
                    $out['set']['__optionsFrom'] = self::provenance($hit);
                }
                $options = $final;
            } elseif ($choice && FieldMutator::hasPlaceholderOptions($field) && $out['missing'] === []) {
                $out['missing'][] = '「'.$label.'」已经是'.self::NAMES[$next].'，但选项内容还不知道，现在是占位的；把选项发给我，或者上传带这一列的表格。';
            }

            if ($item['count'] !== null && count($options) !== $item['count'] && $hit === null && ! FieldMutator::hasPlaceholderOptions($field)) {
                $out['missing'][] = '「'.$label.'」你说要 '.$item['count'].' 个选项，现在是 '.count($options).' 个（'.implode('、', array_slice($options, 0, 8)).'），差的是哪些请告诉我。';
            }
        }

        // 4. 关联到哪张表
        if ($control === 'relation' && $hit === null) {
            $target = $item['target'] !== null ? $this->findForm($item['target'], $selfKey) : null;

            if ($target !== null && ($field['specialSettings']['__targetFormKey'] ?? '') !== $target) {
                $out['set']['relation'] = ['targetFormKey' => $target, 'displayFields' => $this->displayFields($target)];
                $out['errors'][] = '字段「'.$label.'」要关联「'.$this->forms[$target]['name'].'」（targetFormKey='.$target.'）。';
            } elseif ($target === null && $item['target'] !== null) {
                // 没有那张表就别硬改成关联：改了也选不到东西
                $out['missing'][] = '「'.$label.'」要关联的「'.$item['target'].'」在系统里还没有这张表，要不要我先建一张？';
                unset($out['set']['type']);
                $out['errors'] = [];

                return $out;
            }
        }

        // 5. 格式
        $settings = $next === $type ? (array) ($field['specialSettings'] ?? []) : [];

        if ($control === 'money' && ! ($settings['showThousandsSeparator'] ?? false)) {
            $out['set'] += ['semantic' => 'money'];
        } elseif ($control === 'percent' && ($settings['numberFormat'] ?? '') !== 'percent') {
            $out['set'] += ['semantic' => 'percent'];
        } elseif ($control === 'datetime' && ! str_contains((string) ($settings['format'] ?? ''), 'HH')) {
            $out['set'] += ['format' => 'YYYY-MM-DD HH:mm'];
        } elseif ($control === 'date' && str_contains((string) ($settings['format'] ?? ''), 'HH')) {
            $out['set'] += ['format' => 'YYYY-MM-DD'];
        }

        // 6. 必填
        if ($item['required'] !== null && (bool) ($field['required'] ?? false) !== $item['required']) {
            $out['set']['required'] = $item['required'];
        }

        // 7. 默认值：按改完之后的样子来判断能不能用
        $hasDefault = false;

        if ($item['default'] !== null) {
            $after = $this->preview($field, $out['set']);
            $with = $after === null ? null : FieldMutator::withDefault($after, $item['default']);

            if ($with === null) {
                $out['missing'][] = '「'.$label.'」的默认值「'.self::defaultText($item['default']).'」用不上'
                    .(FieldTypeVocabulary::supportsOptions($next) ? '：它不在选项里（'.implode('、', array_slice($options, 0, 8)).'）。' : '：这种控件不支持。');
            } else {
                $hasDefault = true;

                if ($with != $after) {
                    $out['set']['default'] = $item['default'];
                }
            }
        }

        $out['line'] = $this->line($label, $next, $item, $hit, $options, $hasDefault, $out);

        return $out;
    }

    /** 只有选项 / 必填 / 默认值不对时程序直接改，不必让模型重来 */
    private function source(array $item, string $label, array $field, array &$missing): ?array
    {
        if ($item['source'] === null) {
            // 用户只说了「做下拉」，附件里又正好有同名的列：占位选项或者要换控件时，用那一列
            if (RequirementParser::isChoice($item['control']) && $item['options'] === [] && FieldMutator::hasPlaceholderOptions($field)) {
                return AttachmentTables::resolve($this->tables, ['column' => $item['field'] !== '' ? $item['field'] : $label]);
            }

            return null;
        }

        $hit = AttachmentTables::locate($this->tables, $item['source'], $item['field'] !== '' ? $item['field'] : $label);

        if ($hit === null && ($item['source']['column'] ?? null) === null && $item['field'] !== $label) {
            $hit = AttachmentTables::locate($this->tables, $item['source'], $label);
        }

        // 用户没点列名、程序也对不上，而模型按语义引用了某一列：认它的
        if ($hit === null && is_array($field['specialSettings']['__optionsFrom'] ?? null)) {
            $hit = AttachmentTables::resolve($this->tables, $field['specialSettings']['__optionsFrom']);
        }

        if ($hit === null) {
            $columns = AttachmentTables::describeColumns($this->tables);
            $missing[] = $columns === ''
                ? '「'.$label.'」的选项要从附件里取，但附件里没有读到表格数据；请确认已上传，最好是 Excel 或 CSV。'
                : '「'.$label.'」的选项没取到：附件里没有找到'.(($item['source']['column'] ?? null) !== null ? '『'.$item['source']['column'].'』这一列' : '对应的列').'。'.$columns.'。告诉我用哪一列就行。';
        }

        return $hit;
    }

    private function preview(array $field, array $set): ?array
    {
        try {
            $changes = [];

            return FieldMutator::apply($field, $set, $changes);
        } catch (PatchRejectedException) {
            return null;
        }
    }

    private function line(string $label, string $type, array $item, ?array $hit, array $options, bool $hasDefault, array $out): string
    {
        $parts = [];

        if ($hit !== null && $type === 'select_data') {
            $name = $out['base']['name'] ?? $this->forms[$out['set']['relation']['targetFormKey'] ?? '']['name'] ?? '基础资料';
            $parts[] = '在'.AttachmentTables::cite($hit).'里有 '.$hit['count'].' 种取值，做成下拉会很难找，已改成从「'.$name.'」里搜索选择；请把这份附件导入到「'.$name.'」';
        } elseif ($item['control'] !== null || $hit !== null || $item['options'] !== []) {
            $name = $type === 'number' ? match ($item['control']) {
                'money' => '金额', 'percent' => '百分比', default => '数字'
            }
            : ($type === 'date_time' && $item['control'] === 'datetime' ? '日期时间' : (self::NAMES[$type] ?? $type));
            $text = '已做成'.$name;

            if (FieldTypeVocabulary::supportsOptions($type) && ! FieldMutator::hasPlaceholderOptions(['specialSettings' => ['options' => $options]])) {
                $text .= '，选项 '.count($options).' 个';
                $text .= $hit !== null ? '，来自'.AttachmentTables::cite($hit) : '（'.implode('、', array_slice($options, 0, 6)).(count($options) > 6 ? '…' : '').'）';
            } elseif (RequirementParser::isChoice($item['control']) && in_array($type, ['department_picker', 'department_multi', 'member_picker', 'member_multi'], true)) {
                $text .= '（直接从公司'.(str_starts_with($type, 'dep') ? '组织架构' : '成员').'里下拉选）';
            } elseif ($type === 'select_data' && $item['target'] !== null) {
                $text .= '，从「'.($this->forms[$this->findForm($item['target'], '') ?? '']['name'] ?? $item['target']).'」里选';
            }
            $parts[] = $text;
        }

        if ($item['required'] !== null) {
            $parts[] = $item['required'] ? '必填' : '不必填';
        }
        if ($hasDefault) {
            $parts[] = '默认「'.self::defaultText((string) $item['default']).'」';
        }

        return $parts === [] ? '' : '「'.$label.'」'.implode('，', $parts);
    }

    public static function defaultText(string $default): string
    {
        return match ($default) {
            FieldMutator::NOW => '当天',
            FieldMutator::ME => '当前登录人',
            FieldMutator::DEPT => '本部门',
            default => $default,
        };
    }

    /** @return array<string, mixed> 记在字段上的出处（__ 前缀，发布时剥掉） */
    public static function provenance(array $hit): array
    {
        return ['attachment_id' => $hit['attachment_id'], 'filename' => $hit['filename'], 'sheet' => $hit['sheet'], 'column' => $hit['column'], 'count' => count($hit['values'])];
    }

    // ---------- 用户要的字段还不存在 ----------

    /** 按要求造一个字段（模型契约写法，交给 FieldNormalizer）；没说控件的造不出来 */
    public function spec(array $item, string $selfKey = ''): ?array
    {
        if ($item['field'] === '' || ($item['control'] === null && $item['source'] === null && $item['options'] === [])) {
            return null;
        }

        $field = ['label' => mb_substr($item['field'], 0, 20), 'type' => 'input_text', 'parentId' => null, 'required' => false, 'specialSettings' => []];
        $verdict = $this->judge($item, $field, $selfKey);

        return ['label' => $field['label'], 'type' => $verdict['set']['type'] ?? 'input_text'] + $verdict['set'] + ['__base' => $verdict['base']];
    }

    // ---------- 模型给的 options_from ----------

    /**
     * 把模型写的引用换成真实选项。模型写的 __ 开头的键一律清掉：内部标记只能由程序写。
     *
     * @param  array<string, mixed>  $node  一个字段（可含 children）
     * @param  list<string>  $errors
     * @param  array<string, array<string, mixed>>  $bases
     * @return array<string, mixed>
     */
    public function resolveNode(array $node, array &$errors, array &$bases, string $selfKey = '', ?string $label = null): array
    {
        foreach (array_keys($node) as $k) {
            if (is_string($k) && str_starts_with($k, '__')) {
                unset($node[$k]);
            }
        }

        if (is_array($node['children'] ?? null)) {
            $node['children'] = array_map(fn ($c) => is_array($c) ? $this->resolveNode($c, $errors, $bases, $selfKey) : $c, $node['children']);
        }

        $ref = $node['options_from'] ?? $node['optionsFrom'] ?? null;
        unset($node['options_from'], $node['optionsFrom']);

        if (! is_array($ref) || $ref === []) {
            return $node;
        }

        $label ??= is_string($node['label'] ?? null) ? $node['label'] : '';
        $hit = AttachmentTables::resolve($this->tables, $ref) ?? ($label !== '' ? AttachmentTables::resolve($this->tables, ['column' => $label]) : null);

        if ($hit === null) {
            $columns = AttachmentTables::describeColumns($this->tables);
            $errors[] = '字段「'.$label.'」的 options_from 指向的列不存在（attachment_id='.(int) ($ref['attachment_id'] ?? 0).'，column='
                .mb_substr((string) (is_scalar($ref['column'] ?? null) ? $ref['column'] : ''), 0, 40).'）。'
                .($columns !== '' ? '可以引用的列：'.$columns.'。' : '本会话的附件里没有表格数据，不能用 options_from，请直接给 options。');

            return $node;
        }

        $type = FieldTypeVocabulary::normalize(is_string($node['type'] ?? null) ? $node['type'] : null);

        if ($hit['count'] > AttachmentTables::MAX_OPTIONS) {
            [$base, $key] = $this->baseForm($hit, $label !== '' ? $label : $hit['column'], $selfKey);

            if ($base !== null) {
                $bases[$key] = $base;
            }
            unset($node['options']);
            $node['type'] = 'select_data';
            $node['relation'] = ['targetFormKey' => $key, 'displayFields' => [$hit['column']]];

            return $node;
        }

        // 引用了选项却没写对控件：按用户最常说的「下拉」来；update_field 没带 type 时留给原来的控件
        if ($type !== null && ! FieldTypeVocabulary::supportsOptions($type)) {
            $node['type'] = 'select';
        }
        $node['options'] = $hit['values'];
        $node['__optionsFrom'] = self::provenance($hit);

        return $node;
    }

    // ---------- 基础资料表 ----------

    /**
     * 选项超过 200 个：关联一张基础资料表。系统里有对得上的就用它，没有就按附件的列建一张。
     *
     * @return array{0: array{key: string, name: string, purpose: string, fields: list<array<string, mixed>>}|null, 1: string}  [要新建的表（null = 用现成的）, key]
     */
    public function baseForm(array $hit, string $fieldName, string $selfKey = ''): array
    {
        $key = 'frm_ref_'.substr(md5($hit['attachment_id'].'|'.$hit['sheet']), 0, 8);

        if (isset($this->forms[$key])) {
            return [null, $key];
        }

        $wanted = [self::formCore($fieldName), self::formCore($hit['sheet']), self::formCore(AttachmentTables::base($hit['filename'])), self::formCore($hit['column'])];

        foreach ($this->forms as $k => $form) {
            if ($k === $selfKey) {
                continue;
            }
            $core = self::formCore($form['name']);

            foreach ($wanted as $w) {
                if (mb_strlen($w) >= 2 && Names::score($core, $w) >= 2
                    && ($form['fields'] === [] || Names::best($hit['column'], array_map(static fn (array $f): string => (string) ($f['label'] ?? ''), $form['fields']))['score'] >= 1)) {
                    return [null, (string) $k];
                }
            }
        }

        $core = self::formCore($fieldName);
        $name = mb_substr($core !== '' ? $core : $fieldName, 0, 14).'资料';
        $taken = array_map(static fn (array $f): string => $f['name'], $this->forms);

        for ($i = 2; in_array($name, $taken, true); $i++) {
            $name = preg_replace('/\d*$/', '', $name).$i;
        }

        $fields = [];

        foreach ($hit['columns'] as $c) {
            $spec = TypeGuess::fieldSpec($c['type_guess']);
            // 基础资料要整表导入：人员、部门按附件里的文字存，不要求先在系统里建好账号
            $spec = in_array($spec['type'], ['member_picker', 'department_picker', 'attachment', 'image_upload'], true) ? ['type' => 'input_text'] : $spec;
            $fields[] = ['label' => mb_substr($c['name'], 0, 20), 'required' => $c['name'] === $hit['column']] + $spec
                + ($spec['type'] === 'select' ? ['options' => $c['values']] : []);
        }

        // 平台要求一张表至少有几个能填的字段
        foreach ([['编码', 'input_text'], ['说明', 'textarea'], ['启用日期', 'date_time'], ['备注', 'textarea']] as [$label, $type]) {
            if (count($fields) >= 4) {
                break;
            }
            if (! in_array($label, array_column($fields, 'label'), true)) {
                $fields[] = ['label' => $label, 'type' => $type];
            }
        }

        return [['key' => $key, 'name' => $name, 'purpose' => '基础资料：供其它表单选择，数据来自附件', 'fields' => $fields], $key];
    }

    private function findForm(string $name, string $selfKey): ?string
    {
        $names = array_filter(array_map(static fn (array $f): string => $f['name'], $this->forms), static fn ($k): bool => $k !== $selfKey, ARRAY_FILTER_USE_KEY);
        $best = Names::best($name, $names);

        if ($best['keys'] === []) {
            $best = Names::best(self::formCore($name), array_map(self::formCore(...), $names));
        }

        return $best['keys'] === [] ? null : (string) $best['keys'][0];
    }

    /** @return list<string> */
    private function displayFields(string $key): array
    {
        $labels = [];

        foreach ($this->forms[$key]['fields'] ?? [] as $f) {
            if (($f['parentId'] ?? null) === null && in_array($f['type'] ?? '', ['input_text', 'serial_number'], true)) {
                $labels[] = (string) $f['label'];
            }
        }

        usort($labels, static fn (string $a, string $b): int => (int) str_contains($b, '名称') <=> (int) str_contains($a, '名称'));

        return array_slice($labels, 0, 2);
    }

    /** 供应商档案 / 供应商管理 / 供应商信息表 → 供应商 */
    private static function formCore(string $name): string
    {
        $core = (string) preg_replace('/(?:信息表|登记表|明细表|一览表|表单|档案|资料|信息|台账|清单|列表|名录|目录|管理|登记|表|库|单)+$/u', '', Names::core($name));

        return $core !== '' ? $core : Names::core($name);
    }
}
