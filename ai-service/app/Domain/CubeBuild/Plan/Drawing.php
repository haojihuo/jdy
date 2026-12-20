<?php

namespace App\Domain\CubeBuild\Plan;

use App\Domain\Generation\Blueprint\Blueprint;
use App\Domain\Generation\Contract\FieldDefaults;
use App\Domain\Generation\Contract\FieldTypeVocabulary;

/**
 * 把蓝图读成「要搭成什么样」。
 *
 * 蓝图是模型画的，什么毛病都可能有：同表重名、名称超长、选项重复、子表里塞了不让放的字段。
 * 手工设计器保存时会拒绝这些，所以全部在拆步骤之前改好，并告诉用户改了什么。
 *
 * 公式里的字段引用换成 [@代号]，选择数据的显示字段、带出规则也记代号：
 * 人改了标题以后，写进步骤时再换成当时的标题。
 */
final class Drawing
{
    private const DEFAULT_OPTIONS = ['选项1', '选项2', '选项3'];

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $fields = [];

    /** @var array<string, string> 表单代号 => 搭的时候叫什么 */
    private array $names = [];

    /** @var array<string, bool> */
    private array $drawn = [];

    public function __construct(private readonly Blueprint $blueprint) {}

    /** @return list<string> 目录里全部表单的代号，按目录顺序 */
    public function formKeys(): array
    {
        return array_values(array_filter(array_map(static fn (array $c): string => (string) ($c['key'] ?? ''), $this->blueprint->formColumns())));
    }

    /** 图纸画好了，而且至少有一个字段放得上去 —— 空表单设计器存不了 */
    public function drawn(string $key): bool
    {
        return $this->drawn[$key] ??= $this->blueprint->fields($key) !== [] && $this->form($key)['fields'] !== [];
    }

    public function unbuildable(string $key): bool
    {
        return $this->blueprint->fields($key) !== [] && ! $this->drawn($key);
    }

    public function formName(string $key): string
    {
        if ($this->names === []) {
            $taken = [];
            foreach ($this->blueprint->formColumns() as $column) {
                // 两张表单同名，选来源时分不清是哪张
                $name = Text::unique(Text::clean($column['name'] ?? '') ?: '未命名表单', $taken);
                $taken[$name] = true;
                $this->names[(string) ($column['key'] ?? '')] = $name;
            }
        }

        return $this->names[$key] ?? '未命名表单';
    }

    public function nodeType(string $key): string
    {
        return (string) ($this->blueprint->findColumn($key)['node_type'] ?? 'form');
    }

    /** 表单所在的分组；动作表只能建顶层分组，所以只认最近的一层 */
    public function groupOf(string $key): ?string
    {
        $parent = (string) ($this->blueprint->findColumn($key)['parent_key'] ?? '');

        return $parent !== '' && ($this->blueprint->findColumn($parent)['node_type'] ?? '') === 'group' ? $parent : null;
    }

    /**
     * 用得上的分组，按目录顺序。同名的加上一级名字区分。
     *
     * @return array<string, array{name: string, nested: bool}>
     */
    public function groups(): array
    {
        $used = [];
        foreach ($this->formKeys() as $key) {
            if (($g = $this->groupOf($key)) !== null) {
                $used[$g] = true;
            }
        }

        $out = [];
        $taken = [];
        foreach ($this->blueprint->columns() as $column) {
            $key = (string) ($column['key'] ?? '');
            if (! isset($used[$key])) {
                continue;
            }
            $name = Text::clean($column['name'] ?? '') ?: '未命名分组';
            $parent = $this->blueprint->findColumn((string) ($column['parent_key'] ?? ''));
            if (isset($taken[$name]) && $parent !== null) {
                $name = Text::clean($parent['name'] ?? '').'-'.$name;
            }
            $name = Text::unique($name, $taken);
            $taken[$name] = true;
            $out[$key] = ['name' => $name, 'nested' => $parent !== null];
        }

        return $out;
    }

    /** 目录里第一版不搭的东西 */
    public function skippedPages(): int
    {
        return count(array_filter($this->blueprint->columns(), static fn (array $c): bool => ! in_array($c['node_type'] ?? '', ['group', 'form', 'flow_form'], true)));
    }

    /** @return array<string, mixed>|null 这张表单的审批流图 */
    public function flow(string $key): ?array
    {
        foreach ($this->blueprint->approvalFlows() as $flow) {
            if ((string) ($flow['__columnKey'] ?? '') === $key) {
                return is_array($flow['flow'] ?? null) ? $flow['flow'] : [];
            }
        }

        return null;
    }

    /** @return array<string, string> 图纸里的字段编号 => 代号；审批条件按编号引用字段 */
    public function codes(string $key): array
    {
        $out = array_column($this->raw($key), 'code', 'id');
        unset($out['']);

        return $out;
    }

    /** @return list<string> 这张表单要从哪些表单选数据（只算目录里有的） */
    public function targets(string $key): array
    {
        $out = [];
        foreach ($this->raw($key) as $field) {
            if (($field['type'] ?? '') === 'select_data' && ($t = $this->target($field)) !== null) {
                $out[$t] = true;
            }
        }

        return array_map('strval', array_keys($out));
    }

    /**
     * 一张表单要搭成什么样。
     *
     * @param  list<string>  $missing  搭不出来的来源表单：关联改成文字框
     * @param  list<string>  $deferred  要等以后补的来源表单：这次先不放关联字段
     * @return array{key: string, name: string, node_type: string, group: ?string, fields: list<array<string, mixed>>}
     */
    public function form(string $key, array $missing = [], array $deferred = [], ?Notes $notes = null): array
    {
        $notes ??= new Notes;
        $name = $this->formName($key);
        $where = '表单'.Text::short($name);
        $fields = [];
        $hasSerial = false;

        foreach ($this->raw($key) as $raw) {
            $field = $this->field($raw, $where, $missing, $hasSerial, $notes);
            if ($field === null || (isset($field['source']) && in_array($field['source']['form'], $deferred, true))) {
                continue;
            }
            $fields[] = $field;
        }

        $fields = $this->withoutEmptySubforms($fields, $where, $notes);
        [$fields, $renamed] = $this->uniqueTitles($fields, $where, $notes);
        $fields = $this->formulas($fields, $renamed, $where, $notes);
        $codes = array_column($fields, null, 'code');

        foreach ($fields as $i => $field) {
            if (isset($field['fill'])) {
                $fields[$i]['fill'] = array_values(array_filter($field['fill'], static fn (array $r): bool => isset($codes[$r['to']]) && $codes[$r['to']]['type'] !== 'subform'));
            }
        }

        return ['key' => $key, 'name' => $name, 'node_type' => $this->nodeType($key), 'group' => $this->groupOf($key), 'fields' => $fields];
    }

    // ---------- 一个字段 ----------

    /** @return array<string, mixed>|null */
    private function field(array $raw, string $where, array $missing, bool &$hasSerial, Notes $notes): ?array
    {
        $type = (string) $raw['type'];
        $label = Text::clean($raw['label'] ?? '');
        $named = Text::short($label !== '' ? $label : FieldSupport::label($type));
        $settings = is_array($raw['specialSettings'] ?? null) ? $raw['specialSettings'] : [];
        $why = null;

        if ($raw['parent'] !== null) {
            $allowed = FieldSupport::inSubform($type);
            if ($allowed === null) {
                $notes->add("{$where}的子表里放不了「".FieldSupport::label($type)."」，{$named}没有放。");

                return null;
            }
            if ($allowed !== $type) {
                $notes->add("{$where}的子表里放不了「".FieldSupport::label($type)."」，{$named}改用".FieldSupport::label($allowed).'。');
                $type = $allowed;
                $settings = [];
            }
        }

        if (FieldSupport::of($type)['mouse'] === 'no') {
            $notes->add("{$where}的{$named}：".(FieldSupport::of($type)['instead'] ?? '先不放').'。');

            return null;
        }

        if ($type === 'serial_number') {
            if ($hasSerial) {
                $notes->add("{$where}里有两个流水号，平台只允许一个，{$named}改成了单行文本。");
                $type = 'input_text';
                $settings = [];
            }
            $hasSerial = true;
        }

        $source = null;
        $fill = null;

        if ($type === 'select_data') {
            $target = $this->target($raw);
            if ($target === null || in_array($target, $missing, true)) {
                $notes->add("{$where}的{$named}要从别的表单选数据，但那张表单".($target === null ? '不在这次的清单里' : '这次搭不了').'，先用单行文本代替。');
                $type = 'input_text';
                $settings = [];
                $why = '来源表单还没有，先用文字填';
            } else {
                $source = ['form' => $target, 'display' => $this->displayCodes($settings, $target)];
                $fill = $this->fillRules($settings, $target, $raw);
            }
        }

        foreach (FieldSupport::manualSettings($type, $settings) as $setting) {
            $notes->manual($setting);
        }

        $span = (string) ($raw['layoutSpan'] ?? '');
        $placeholder = Text::cut(Text::clean($settings['placeholder'] ?? ''), 200);
        $options = null;
        $default = null;

        if (FieldTypeVocabulary::supportsOptions($type)) {
            $options = $this->options($settings, $where, $named, $notes);
            $value = $settings['defaultValue'] ?? '';
            if (in_array($type, ['select', 'radio'], true) && is_scalar($value) && in_array(Text::clean($value), $options, true) && ($settings['defaultMode'] ?? 'custom') === 'custom') {
                $default = Text::clean($value);
            }
        }

        return [
            'code' => (string) $raw['code'],
            'label' => $label !== '' ? $label : FieldSupport::label($type),
            'type' => $type,
            'parent' => $raw['parent'],
            'required' => ($raw['required'] ?? false) && FieldSupport::hasSwitch($type, 'required'),
            'visible' => ($raw['visible'] ?? true) || ! FieldSupport::hasSwitch($type, 'visible'),
            'readonly' => ($raw['readonly'] ?? false) && FieldSupport::hasSwitch($type, 'readonly'),
            'span' => $raw['parent'] === null && FieldSupport::hasSpan($type) && in_array($span, ['1/4', '1/3', '1/2', '2/3', '3/4', 'full'], true) && $type === $raw['type'] ? $span : FieldTypeVocabulary::defaultSpan($type),
            'placeholder' => FieldSupport::hasPlaceholder($type) && $placeholder !== '' ? $placeholder : (string) (FieldDefaults::for($type)['placeholder'] ?? ''),
            'description' => FieldSupport::hasDescription($type) ? Text::cut(Text::clean($raw['description'] ?? ''), 500) : '',
            'options' => $options,
            'default' => $default,
            'formula' => ($settings['defaultMode'] ?? '') === 'formula' ? trim((string) ($settings['defaultFormulaText'] ?? '')) : '',
            'source' => $source,
            'fill' => $fill,
            'why' => $why,
        ];
    }

    /** @return list<string> */
    private function options(array $settings, string $where, string $named, Notes $notes): array
    {
        $out = [];
        foreach ((array) ($settings['options'] ?? []) as $option) {
            $text = mb_substr(Text::clean(is_array($option) ? ($option['label'] ?? '') : $option), 0, 60);
            if ($text !== '') {
                $out['#'.$text] = $text;
            }
        }
        $out = array_values($out);

        if ($out === [] || $out === self::DEFAULT_OPTIONS) {
            $notes->add("{$where}的{$named}还没有定选项，先放三个占位的，请改成您要的。");

            return self::DEFAULT_OPTIONS;
        }
        if (count($out) > 200) {
            $notes->add("{$where}的{$named}有 ".count($out).' 个选项，一次只能放 200 个，剩下的请改用基础资料表。');
        }

        return array_slice($out, 0, 200);
    }

    // ---------- 关联 ----------

    private function target(array $field): ?string
    {
        $wanted = trim((string) ($field['specialSettings']['__targetFormKey'] ?? ''));
        $byName = (string) ($field['specialSettings']['sourceFormName'] ?? '');
        $keys = $this->formKeys();

        foreach (array_filter([$wanted, 'frm_'.$wanted, (string) preg_replace('/^frm_/', '', $wanted)]) as $key) {
            if ($wanted !== '' && in_array($key, $keys, true)) {
                return $key;
            }
        }
        // 关联阶段还没跑的时候，模型可能把代号写成了名字
        foreach (array_filter([$wanted, $byName]) as $name) {
            foreach ($keys as $key) {
                if (Text::cut(Text::clean($name), Text::TITLE_MAX) === $this->formName($key)) {
                    return $key;
                }
            }
        }

        return null;
    }

    /** @return list<string> 来源表单里要显示的字段代号；空 = 写步骤时取前两个 */
    private function displayCodes(array $settings, string $target): array
    {
        $out = [];
        foreach ((array) ($settings['selectedDisplayFields'] ?? []) as $label) {
            $field = $this->find($this->raw($target), $label, true);
            if ($field !== null && $field['parent'] === null && FieldTypeVocabulary::isDataBearing((string) $field['type'])) {
                $out[(string) $field['code']] = true;
            }
        }

        return array_slice(array_map('strval', array_keys($out)), 0, 10);
    }

    /** @return list<array{from: string, to: string}> 两头都是代号 */
    private function fillRules(array $settings, string $target, array $self): array
    {
        $raw = $settings['__mappingRules'] ?? $settings['mappingRules'] ?? [];
        $own = $this->raw($this->ownerOf($self));
        $out = [];

        foreach (is_array($raw) ? $raw : [] as $rule) {
            $from = $this->find($this->raw($target), $rule['sourceFieldId'] ?? $rule['from'] ?? '');
            $to = $this->find($own, $rule['targetFieldId'] ?? $rule['to'] ?? '');
            if ($from !== null && $to !== null && $from['parent'] === null && $to['code'] !== $self['code'] && ! isset($out[$to['code']])) {
                $out[$to['code']] = ['from' => (string) $from['code'], 'to' => (string) $to['code']];
            }
        }

        return array_slice(array_values($out), 0, 20);
    }

    private function ownerOf(array $field): string
    {
        return (string) $field['__form'];
    }

    /** 按编号、代号、标题找字段 */
    private function find(array $fields, mixed $token, bool $titleOnly = false): ?array
    {
        $token = is_scalar($token) ? trim((string) $token) : '';
        if ($token === '') {
            return null;
        }
        foreach ($titleOnly ? ['label'] : ['id', 'code', 'label'] as $by) {
            foreach ($fields as $field) {
                if (($by === 'label' ? Text::clean($field[$by] ?? '') === Text::clean($token) : (string) ($field[$by] ?? '') === $token)) {
                    return $field;
                }
            }
        }

        return null;
    }

    // ---------- 整张表单 ----------

    /**
     * 原始字段：按顺序排好，parent 换成代号，标签页拆成分割线加平铺字段。
     *
     * @return array<int, array<string, mixed>>
     */
    private function raw(string $key): array
    {
        if (isset($this->fields[$key])) {
            return $this->fields[$key];
        }

        $rows = array_values(array_filter($this->blueprint->fields($key), 'is_array'));
        $index = 0;
        $rows = array_map(static function (array $f) use (&$index): array {
            $f['__at'] = [(int) ($f['order'] ?? PHP_INT_MAX), $index++];

            return $f;
        }, $rows);
        usort($rows, static fn (array $a, array $b): int => $a['__at'] <=> $b['__at']);

        $codes = [];
        $used = [];
        foreach ($rows as $i => $f) {
            $code = preg_match('/^[A-Za-z][A-Za-z0-9_]{0,59}$/', (string) ($f['code'] ?? '')) === 1 ? (string) $f['code'] : 'item_'.($i + 1);
            for ($n = 2, $try = $code; isset($used[$try]); $n++) {
                $try = $code.'_'.$n;
            }
            $used[$try] = true;
            $rows[$i]['code'] = $try;
            $rows[$i]['__form'] = $key;
            $codes[(string) ($f['id'] ?? '')] = $i;
        }

        $out = [];
        $children = static fn (string $id): array => array_values(array_filter($rows, static fn (array $f): bool => $id !== '' && (string) ($f['parentId'] ?? '') === $id));
        $push = function (array $field, ?string $parent) use (&$push, &$out, $children): void {
            $type = FieldTypeVocabulary::normalize(is_string($field['type'] ?? null) ? $field['type'] : null) ?? 'unknown';
            $kids = $children((string) ($field['id'] ?? ''));

            if ($type === 'tabs') {
                $tabs = (array) ($field['specialSettings']['tabs'] ?? []);
                foreach ($tabs as $n => $tab) {
                    $mine = array_filter($kids, static fn (array $k): bool => (string) ($k['tabId'] ?? '') === (string) ($tab['id'] ?? '') || ($n === 0 && ($k['tabId'] ?? null) === null));
                    if ($mine !== []) {
                        $out[] = ['id' => '', 'code' => $field['code'].'_part'.($n + 1), 'label' => $tab['label'] ?? '', 'type' => 'divider', 'parent' => null, '__form' => $field['__form']];
                        foreach ($mine as $kid) {
                            $push($kid, null);
                        }
                    }
                }
                $out[] = array_replace($field, ['type' => $type, 'parent' => null]);

                return;
            }

            $out[] = array_replace($field, ['type' => $type, 'parent' => $parent]);
            foreach ($kids as $kid) {
                $push($kid, $type === 'subform' ? (string) $field['code'] : $parent);
            }
        };

        foreach ($rows as $field) {
            $parentId = (string) ($field['parentId'] ?? '');
            // 父字段找不到的当成顶层，不能让它悄悄消失
            if ($parentId === '' || ! isset($codes[$parentId])) {
                $push($field, null);
            }
        }

        return $this->fields[$key] = $out;
    }

    /** 没有列的子表放上去只是一个空框；没有列的原因通常是子字段放不了 */
    private function withoutEmptySubforms(array $fields, string $where, Notes $notes): array
    {
        $parents = array_filter(array_column($fields, 'parent'));

        return array_values(array_filter($fields, static function (array $f) use ($parents, $where, $notes): bool {
            if ($f['type'] !== 'subform' || in_array($f['code'], $parents, true)) {
                return true;
            }
            $notes->add("{$where}的子表".Text::short($f['label']).'还没有定列，先不放。');

            return false;
        }));
    }

    /**
     * 同一层（主表一层、每个子表各一层）标题不重复，且不超过 50 字。
     *
     * @return array{0: list<array<string, mixed>>, 1: array<string, string>} 改好的字段、代号 => 原标题
     */
    private function uniqueTitles(array $fields, string $where, Notes $notes): array
    {
        $taken = [];
        $original = [];
        // 先占住所有没重的原名，免得加序号后又撞上别人的名字
        foreach ($fields as $f) {
            $reserved[$f['parent'] ?? ''][Text::cut($f['label'], Text::TITLE_MAX)] = true;
        }

        foreach ($fields as $i => $field) {
            $scope = $field['parent'] ?? '';
            $original[$field['code']] = $field['label'];
            $title = Text::cut($field['label'], Text::TITLE_MAX);

            if ($field['type'] !== 'divider') {
                if (isset($taken[$scope][$title])) {
                    $title = Text::unique($title, $taken[$scope] + ($reserved[$scope] ?? []));
                    $notes->add("{$where}里有重名的".Text::short($field['label']).'，后一个改叫'.Text::short($title, 16).'。');
                    $fields[$i]['why'] ??= '和前面的字段重名，加个序号分开';
                } elseif ($title !== $field['label']) {
                    $notes->add("{$where}的".Text::short($field['label']).'名称太长，已缩短到 '.Text::TITLE_MAX.' 字。');
                }
                $taken[$scope][$title] = true;
            }
            $fields[$i]['label'] = $title;
        }

        return [$fields, $original];
    }

    /**
     * 公式：[标题] 换成 [@代号]。引用不到的、互相绕圈的整条不要 —— 设计器保存时会拒绝。
     *
     * @param  array<string, string>  $original
     */
    private function formulas(array $fields, array $original, string $where, Notes $notes): array
    {
        $refs = [];
        foreach ($fields as $f) {
            foreach ([$original[$f['code']], $f['label']] as $title) {
                foreach ($f['parent'] !== null ? [$original[$f['parent']], array_column($fields, 'label', 'code')[$f['parent']]] : [null] as $parent) {
                    $refs[$parent === null ? $title : $parent.'-'.$title] ??= $f['code'];
                }
            }
        }

        $uses = [];
        foreach ($fields as $i => $field) {
            if ($field['formula'] === '') {
                continue;
            }
            $bad = ! FieldSupport::hasFormula($field['type']) || mb_strlen($field['formula']) > 900;
            $codes = [];
            $text = (string) preg_replace_callback('/\[([^\]]+)\]/u', static function (array $m) use ($refs, &$bad, &$codes): string {
                $code = $refs[trim($m[1])] ?? null;
                $bad = $bad || $code === null;
                $codes[] = (string) $code;

                return '[@'.$code.']';
            }, $field['formula']);

            $fields[$i]['formula'] = $bad ? '' : $text;
            $uses[$field['code']] = $bad ? [] : $codes;
            if ($bad) {
                $fields[$i]['readonly'] = false;
                $notes->add("{$where}的".Text::short($field['label']).'公式用到的字段对不上，先不设公式，请手工补。');
            }
        }

        foreach ($fields as $i => $field) {
            if ($field['formula'] !== '' && $this->loops($field['code'], $uses)) {
                $fields[$i]['formula'] = '';
                $fields[$i]['readonly'] = false;
                $uses[$field['code']] = [];
                $notes->add("{$where}的".Text::short($field['label']).'公式绕回了自己，先不设公式，请手工补。');
            }
        }

        return $fields;
    }

    /** @param array<string, list<string>> $uses */
    private function loops(string $start, array $uses): bool
    {
        $seen = [];
        $queue = $uses[$start] ?? [];
        while ($queue !== []) {
            $code = array_pop($queue);
            if ($code === $start) {
                return true;
            }
            if (! isset($seen[$code])) {
                $seen[$code] = true;
                array_push($queue, ...($uses[$code] ?? []));
            }
        }

        return false;
    }
}
